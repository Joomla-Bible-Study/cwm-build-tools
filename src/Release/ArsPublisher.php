<?php

declare(strict_types=1);

namespace CWM\BuildTools\Release;

use CWM\BuildTools\Http\HttpResponse;
use CWM\BuildTools\Http\HttpTransport;

/**
 * Create or update a release and its download item in Akeeba Release System.
 *
 * Vetted against akeeba/release-system 7.5.0 (`development`, which is the
 * branch carrying the JSON:API — `main` is still the Joomla 3 layout and has
 * no `component/api` at all). Everything below that looks like a quirk is a
 * quirk of that code, with the reference alongside it.
 *
 * ## Why an upsert has to be exactly right
 *
 * Every write here is create-or-update against a live public download page,
 * and both halves report success. A lookup that wrongly misses takes the
 * create branch and publishes a *second* release for a version that already
 * exists (#37); a lookup that wrongly hits PATCHes over a different release.
 * The lookups are therefore the code that must not be wrong silently, and
 * the reason this class refuses to guess when it cannot read.
 *
 * ## What the API demands
 *
 * - **Bare query parameters, not JSON:API `filter[...]`.** Releases- and
 *   ItemsController map the input keys `category_id` / `release_id` onto
 *   `filter.*` themselves (ReleasesController::displayList). Sent as
 *   `filter[category_id]` the value arrives as a PHP array named `filter`,
 *   the mapping finds nothing, and the filter is silently not applied — over
 *   a response capped at 20 rows.
 * - **`page[limit]` raises that cap.** `list[limit]` is ignored.
 * - **A flat JSON body.** `AssertApiAccess::getRequestData()` json_decodes the
 *   raw body, so top-level keys are the record fields; there is no `data`
 *   envelope to wrap them in.
 * - **`Accept: application/vnd.api+json`.** Joomla's API app answers 406 to
 *   `application/json`.
 *
 * ## `notes` is HTML, not Markdown
 *
 * ARS renders a release's notes as HTML on the public download page, and that
 * page is the only changelog a site administrator following an update link
 * ever sees. Markdown handed over as-is is not converted: the public 10.3.6
 * page showed "## What's Changed * fix(api): ..." with every marker literal
 * and the whole changelog collapsed onto one line. Callers convert first —
 * scripts/render-notes.php does it for the shell pipeline — and
 * {@see assertRenderedNotes} refuses the obvious cases of forgetting.
 *
 * ## `changelog_url` is what Joomla's Update screen shows
 *
 * Extensions → Update reads the changelog from the update stream's
 * `<changelogurl>`, not from the installed manifest (that one is for
 * Extensions → Manage). The CWM ARS fork takes the stream's value from the
 * release's `changelog_url` and, when it is empty, from `<infourl>`: the HTML
 * download page, which Joomla's changelog parser cannot read, so the Changelog
 * popup comes up empty (Proclaim 10.7.4). The publish script sets it from the
 * project's `changelog.url` on every publish, because a PATCH that leaves a
 * field out gets the form default and would put the HTML page back.
 * {@see assertChangelogUrl} refuses a value Joomla could not fetch.
 *
 * ## Two silent-coercion traps this refuses to walk into
 *
 * - **`maturity`.** ReleaseTable::check() replaces anything outside
 *   alpha/beta/rc/stable with **'beta'** — no error. A typo publishes a
 *   stable release as beta, and Joomla's updater hides it from sites that
 *   don't opt into pre-release updates.
 * - **`environments`.** An item with none makes ARS emit update XML with
 *   bogus php_minimum / targetplatform requirements that block the update on
 *   every real site; Proclaim 10.3.4-10.4.0 all shipped that way (#58).
 *   ItemTable stores the field as a JSON-encoded array, so a JSON array is
 *   what goes on the wire.
 * - **`ordering`.** ARS reads "latest release" as "lowest `ordering` in the
 *   category", never as newest version or date, and assigns nothing useful on
 *   its own — the column has no DEFAULT and ReleaseTable::check() only turns
 *   null into 0. Publish without setting it and every release ties at 0, so
 *   the Latest Releases page freezes on whichever row the database returns
 *   last. It is also the one field where *omitting* it on an update is
 *   destructive rather than neutral: release.xml declares `default="0"`, the
 *   form fills defaults for absent fields, so a PATCH that leaves it out drags
 *   that release to the front of its category. This class therefore always
 *   sends it — one below the category minimum when creating, unchanged when
 *   updating. See {@see orderingForNewest} (#77).
 *
 * ## Authorisation, as of ARS 7.5.0
 *
 * 7.5.0 added AssertApiAccess: every list and read now requires `core.manage`
 * on com_ars, and create/edit are additionally gated on
 * `core.create` / `core.edit` for the *specific category*. A token that
 * published happily against 7.4.x can start returning 403 after the site
 * upgrades. That is precisely the failure this class must not paper over —
 * a 403 on the lookup would otherwise read as "no such release" and publish
 * a duplicate, so a non-2xx read is a hard error, never "not found".
 */
final class ArsPublisher
{
    /** Maturity values ReleaseTable::check() accepts without rewriting. */
    public const MATURITIES = ['alpha', 'beta', 'rc', 'stable'];

    /**
     * Security severities by name, as CWM's ARS fork stores them.
     *
     * Above 0 the update stream emits `<security>N</security>`, and Joomla 6.2
     * and later flag the update as a security release. lib/ars.sh's
     * cwm_ars_security_level() holds the same map for the shell's early check.
     */
    public const SECURITY_LEVELS = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];

    /**
     * Rows requested per lookup. The API defaults to 20, which is fewer than
     * the releases in an active category and is not ordered by anything
     * useful, so the wanted version can simply fall outside the window.
     */
    private const PAGE_LIMIT = 200;

    /**
     * Release fields that ARS reads in the API user's time zone.
     *
     * release.xml declares both as calendar fields with `filter="user_utc"`, so
     * a bare datetime sent through the API is read as the token user's local
     * time and stored in UTC. Records here hold UTC, as ARS stores and returns
     * them, and {@see inUserTime()} converts them on the way out.
     */
    private const USER_TIME_FIELDS = ['created', 'modified'];

    private readonly string $apiBase;

    /**
     * @param string             $endpoint     The ARS site's base URL.
     * @param string             $apiToken     A Joomla API token.
     * @param HttpTransport      $http         The transport requests go through.
     * @param \DateTimeZone|null $userTimezone The token user's time zone, which
     *                                         ARS reads dates in. Null sends them
     *                                         as UTC, which is right only when
     *                                         that user's zone is UTC; see
     *                                         {@see userTimezone()}.
     */
    public function __construct(
        string $endpoint,
        private readonly string $apiToken,
        private readonly HttpTransport $http,
        private readonly ?\DateTimeZone $userTimezone = null,
    ) {
        $this->apiBase = rtrim($endpoint, '/') . '/api/index.php/v1/ars';
    }

    /**
     * The API token user's time zone, from `ars.timezone`.
     *
     * Only an IANA name is accepted. PHP also parses a fixed offset such as
     * `-06:00` or an abbreviation such as `CST`, but neither follows daylight
     * saving, so every date would be an hour off for half the year.
     *
     * @param  mixed $name The configured value; null or '' when it is not set.
     *
     * @return \DateTimeZone|null Null when the setting is absent.
     */
    public static function userTimezone(mixed $name): ?\DateTimeZone
    {
        if ($name === null || $name === '') {
            return null;
        }

        if (!\is_string($name) || !\in_array($name, \DateTimeZone::listIdentifiers(), true)) {
            throw new \InvalidArgumentException(sprintf(
                'ars.timezone must be an IANA time zone name such as "America/Chicago" or "UTC" (got %s). '
                . 'A fixed offset or an abbreviation does not follow daylight saving, so release dates '
                . 'would be an hour off for half the year.',
                var_export($name, true)
            ));
        }

        return new \DateTimeZone($name);
    }

    /**
     * Publish a version: upsert the release, then upsert its download item.
     *
     * @param  array<string, mixed> $release Release fields; `category_id` and
     *                                       `version` are required.
     * @param  array<string, mixed> $item    Item fields; `url` and `environments`
     *                                       are required. `release_id` is filled
     *                                       in from the upserted release.
     *
     * @return array{releaseId: int, itemId: int, releaseCreated: bool, itemCreated: bool}
     */
    public function publish(array $release, array $item): array
    {
        $releaseResult = $this->upsertRelease($release);

        $item['release_id'] = $releaseResult['id'];

        $itemResult = $this->upsertItem($item);

        return [
            'releaseId'      => $releaseResult['id'],
            'itemId'         => $itemResult['id'],
            'releaseCreated' => $releaseResult['created'],
            'itemCreated'    => $itemResult['created'],
        ];
    }

    /**
     * Create the release for this version, or update it if it already exists.
     *
     * @param  array<string, mixed> $release
     *
     * @return array{id: int, created: bool}
     */
    public function upsertRelease(array $release): array
    {
        $categoryId = (int) ($release['category_id'] ?? 0);
        $version    = (string) ($release['version'] ?? '');

        if ($categoryId <= 0) {
            throw new \InvalidArgumentException('ARS release requires a positive category_id.');
        }

        if ($version === '') {
            throw new \InvalidArgumentException('ARS release requires a version.');
        }

        self::assertMaturity((string) ($release['maturity'] ?? 'stable'));
        self::assertRenderedNotes((string) ($release['notes'] ?? ''));

        $existing = $this->findRelease($categoryId, $version);

        if ($existing !== null) {
            $existingId = (int) $existing['id'];

            // Preserve the ordering this release already has. Omitting the key
            // does NOT leave it alone — release.xml declares ordering with
            // default="0", the form fills the default for absent fields, and
            // the release silently jumps to 0. Re-publishing a version to fix
            // its notes would otherwise drag it to the front of its category.
            $release['ordering'] ??= $existing['ordering'];

            // The same applies to the security severity, which a re-publish to
            // correct the notes would otherwise put back to None. Keyed on
            // presence, not value: an explicit 0 ("none") must still be sent.
            if (!\array_key_exists('security', $release) && $existing['security'] !== null) {
                $release['security'] = $existing['security'];
            }

            // ReleaseTable::check() is a full-record check; PATCHing a subset
            // is how fields get reset to defaults. The caller passes the whole
            // record, and `id` goes with it so the body agrees with the route.
            $this->send('PATCH', "/releases/{$existingId}", $this->inUserTime(['id' => $existingId] + $release));

            return ['id' => $existingId, 'created' => false];
        }

        $release['ordering'] ??= $this->orderingForNewest($categoryId);

        $response = $this->send('POST', '/releases', $this->inUserTime($release));

        return ['id' => $this->idFromWriteResponse($response, 'release'), 'created' => true];
    }

    /**
     * The `ordering` value that makes a new release the latest in its category.
     *
     * ARS decides "latest" with an anti-join in ReleasesModel::getListQuery()
     * (`filter.latest`): it keeps the releases with **no published sibling of a
     * smaller `ordering`**, i.e. the *minimum* ordering in the category. Version
     * numbers and dates are never consulted. Whatever holds the lowest ordering
     * is what the Latest Releases page shows, forever, no matter what is
     * published afterwards.
     *
     * ARS itself never assigns a useful value: `#__ars_releases.ordering` is
     * `bigint unsigned NOT NULL` with no DEFAULT, and ReleaseTable::check() only
     * does `$this->ordering = $this->ordering ?? 0`. So every release published
     * without an explicit ordering lands on 0, they all tie for the minimum, the
     * anti-join returns all of them, and Latest\HtmlView keeps whichever row the
     * database happened to return last. That is how christianwebministries.org
     * ended up serving Proclaim 10.3.1 for three months while 10.5.7 was out
     * (cwm-build-tools#77).
     *
     * Going one below the current minimum makes the new release the unique
     * minimum and touches no other record — which matters, because "just bump
     * the old one out of the way" would mean PATCHing a live release, and a
     * PATCH has to carry the whole record (see the ordering note above) so it
     * re-runs check() over that release's notes. One release, one write.
     *
     * @throws \RuntimeException When the category has no room below its minimum.
     */
    private function orderingForNewest(int $categoryId): int
    {
        $rows = $this->categoryReleases($categoryId);

        $orderings = array_map(
            static fn (array $row): int => (int) (($row['attributes'] ?? [])['ordering'] ?? 0),
            $rows
        );

        // An empty category: start at 1 rather than 0, so the next release has
        // somewhere to go.
        if ($orderings === []) {
            return 1;
        }

        $minimum = min($orderings);

        if ($minimum <= 0) {
            throw new \RuntimeException(sprintf(
                'ARS category %d has a release at ordering 0, so there is no room to place this one below it. '
                . '`ordering` is unsigned, 0 is the floor, and a tie for the lowest value is exactly the bug '
                . 'that made the Latest Releases page stick on an old version (cwm-build-tools#77). '
                . 'Renumber the category once, then re-run this publish: '
                . '`composer ars-reorder -- --category %d` shows what it would change, and '
                . '`composer ars-reorder -- --category %d --apply` does it. That spaces the category out so '
                . 'this does not come back after the next publish, which is what dragging to the top in the '
                . 'ARS backend would leave you with.',
                $categoryId,
                $categoryId,
                $categoryId
            ));
        }

        return $minimum - 1;
    }

    /**
     * Renumber a category so the newest release sorts first, with gaps.
     *
     * {@see orderingForNewest} places each new release one below the category
     * minimum, which works until the minimum reaches 0 — `ordering` is
     * unsigned, so there is no room below that and the publish stops. A
     * category numbered contiguously from 1 therefore has exactly one publish
     * of headroom, which is what a drag-to-top in the ARS backend leaves
     * behind: Joomla's saveOrderAjax renumbers 1..N with no gaps.
     *
     * This spaces the category out instead. Releases are numbered newest-first
     * as `stride`, `2 * stride`, `3 * stride`, so the newest is the minimum ARS
     * looks for, the public category listing (ordered by this same column) runs
     * newest to oldest, and there are `stride - 1` publishes of room underneath
     * before anyone has to think about this again.
     *
     * Ordering by `created` rather than by version string is deliberate: version
     * strings do not sort (10.3.10 vs 10.3.2), and a release's date is what the
     * download page shows anyway.
     *
     * ## What a write here costs
     *
     * Only releases whose ordering actually changes are written, and each write
     * is a PATCH carrying that release's whole record — a partial PATCH would
     * blank fields to their form defaults (see the `ordering` note on this
     * class). So `check()` re-runs on those releases, which re-filters their
     * notes through Joomla's InputFilter. That is idempotent on already-filtered
     * HTML, but it is a write to a live download page and the reason `$apply`
     * defaults to false.
     *
     * The record also carries the release's `created` and `modified`, which ARS
     * reads in the API user's time zone. Applying therefore needs that zone:
     * sent as UTC, every date would move by the user's offset on every run, and
     * `created` is what the next run sorts by.
     *
     * Note the record sent back is what the API returns, and the API does not
     * expose a release's tags. A release that has tags may lose them. ARS gained
     * tags in 7.4 and CWM has never set any, so this is a caveat rather than a
     * known loss — check before running it against a category that uses them.
     *
     * @param  int  $categoryId Category to renumber.
     * @param  int  $stride     Gap between releases. 100 gives 99 publishes of room.
     * @param  bool $apply      false plans without writing anything.
     *
     * @return array{stride: int, applied: bool, changes: list<array{id: int, version: string, from: int, to: int}>}
     */
    public function reorderCategory(int $categoryId, int $stride = 100, bool $apply = false): array
    {
        if ($stride < 2) {
            throw new \InvalidArgumentException(
                "A stride of {$stride} leaves no room to publish into. Use at least 2, and prefer 100 or more "
                . 'unless the category is nearly dormant — each publish consumes one step.'
            );
        }

        if ($apply && $this->userTimezone === null) {
            throw new \LogicException(
                'Refusing to apply without the API user\'s time zone (ars.timezone). Each write sends a release\'s '
                . 'dates back, and ARS reads them in that user\'s time zone, so every run would shift every date by '
                . 'that user\'s UTC offset. Set ars.timezone, to "UTC" if that is the user\'s zone.'
            );
        }

        $rows = $this->categoryReleases($categoryId);

        usort($rows, static function (array $a, array $b): int {
            $aa = $a['attributes'] ?? [];
            $ba = $b['attributes'] ?? [];

            // Newest first. `created` is an ARS datetime string; fall back to
            // the id, which is monotonic, when it is missing or unparseable.
            $at = strtotime((string) ($aa['created'] ?? '')) ?: 0;
            $bt = strtotime((string) ($ba['created'] ?? '')) ?: 0;

            return $bt <=> $at ?: ((int) ($ba['id'] ?? 0) <=> (int) ($aa['id'] ?? 0));
        });

        $changes = [];
        $writes  = [];

        foreach (array_values($rows) as $index => $row) {
            $attributes = $row['attributes'] ?? [];
            $target     = ($index + 1) * $stride;
            $current    = (int) ($attributes['ordering'] ?? 0);

            if ($current === $target) {
                continue;
            }

            $changes[] = [
                'id'      => (int) ($attributes['id'] ?? 0),
                'version' => (string) ($attributes['version'] ?? '?'),
                'from'    => $current,
                'to'      => $target,
            ];

            if ($apply) {
                $attributes['ordering'] = $target;

                // Converted, and so checked, before the first write goes out.
                $writes[(int) $attributes['id']] = $this->inUserTime($attributes);
            }
        }

        foreach ($writes as $id => $record) {
            $this->send('PATCH', '/releases/' . $id, $record);
        }

        return ['stride' => $stride, 'applied' => $apply, 'changes' => $changes];
    }

    /**
     * Every release in a category, refusing a read that may be truncated.
     *
     * A minimum — or a renumbering — taken from part of a category is worse
     * than no answer: it would place a release above a sibling that was never
     * seen, and the publish would report success.
     *
     * @return list<array<string, mixed>>
     */
    private function categoryReleases(int $categoryId): array
    {
        $query = http_build_query([
            'category_id' => $categoryId,
            'page'        => ['limit' => self::PAGE_LIMIT],
        ]);

        $rows = $this->readList("/releases?{$query}", 'releases');

        if (\count($rows) >= self::PAGE_LIMIT) {
            throw new \RuntimeException(sprintf(
                'ARS category %d returned the full %d-row page, so this may not be all of it and the lowest '
                . '`ordering` cannot be established. Refusing to guess: a release ordered above an unseen '
                . 'sibling would not become the latest, and nothing about the publish would say so. '
                . 'Raise ArsPublisher::PAGE_LIMIT above the number of releases in the category.',
                $categoryId,
                self::PAGE_LIMIT
            ));
        }

        return $rows;
    }

    /**
     * Create the download item for this artifact, or update it if present.
     *
     * @param  array<string, mixed> $item
     *
     * @return array{id: int, created: bool}
     */
    public function upsertItem(array $item): array
    {
        $releaseId = (int) ($item['release_id'] ?? 0);
        $isFile    = ($item['type'] ?? 'link') === 'file';
        $url       = (string) ($item['url'] ?? '');
        $filename  = (string) ($item['filename'] ?? '');

        if ($releaseId <= 0) {
            throw new \InvalidArgumentException('ARS item requires a positive release_id.');
        }

        if ($isFile && ($filename === '' || $filename !== self::basename($filename))) {
            throw new \InvalidArgumentException(
                'An ARS file item requires a bare filename inside the category\'s repository directory.'
            );
        }

        if (!$isFile && $url === '') {
            throw new \InvalidArgumentException('ARS item requires a download url.');
        }

        self::assertEnvironments($item['environments'] ?? null);

        $item['environments'] = self::environmentsForTransport($item['environments']);

        // A hosted file and a GitHub link for the same zip are the same download:
        // switching a release from one to the other updates the item in place.
        $existingId = $this->findItemId($releaseId, $isFile ? $filename : self::basename($url));

        if ($existingId !== null) {
            $this->send('PATCH', "/items/{$existingId}", ['id' => $existingId] + $item);

            return ['id' => $existingId, 'created' => false];
        }

        $response = $this->send('POST', '/items', $item);

        return ['id' => $this->idFromWriteResponse($response, 'item'), 'created' => true];
    }

    /**
     * Send environment ids as a JSON object (`{"0":"44","1":"45"}`), not a list.
     *
     * Hosts running ModSecurity with the OWASP Core Rule Set flatten a JSON
     * array into argument names like `environments.environments`. CRS rule
     * 930120 ("OS File Access Attempt") matches the phrase `.env` in argument
     * names, scoring 5 per element — three environments reach the blocking
     * threshold and the request never reaches ARS. The host logs 418 and
     * serves a bare 500 page (DreamHost, CRS 4.7, pkg_licenseportal 1.5.2).
     * As an object the names are `environments.0`, which match nothing, and
     * PHP decodes sequential keys back to the same list ARS stores.
     *
     * @param  list<int|string> $environments
     */
    public static function environmentsForTransport(array $environments): \stdClass
    {
        return (object) array_values($environments);
    }

    /**
     * The id of the release with exactly this version, or null if there is none.
     *
     * The API-side `search` is a substring match — searching 10.3.1 also
     * returns 10.3.10 — so the version comparison happens here, on the
     * exact string.
     */
    public function findReleaseId(int $categoryId, string $version): ?int
    {
        $release = $this->findRelease($categoryId, $version);

        return $release === null ? null : $release['id'];
    }

    /**
     * Refuse to publish into an update stream that would offer the release to nobody.
     *
     * A stream's settings are likeliest to be wrong at its first release, new or
     * reused, and the post-publish check can't help that release: the feed is
     * empty until it exists. So the stream is read before the first write and
     * compared with the package that ships.
     *
     * Only a stream that was read and is wrong stops the publish. In cwm-release
     * this runs after the GitHub release is out, so a failed read is a warning
     * rather than a new way for a release to end half done: a 404 from a
     * plg_webservices_ars without /updatestreams, a 403, a 5xx, or a body that
     * isn't JSON:API.
     *
     * @return string|null A warning when the stream couldn't be read; null when
     *                     it was read and serves the package.
     *
     * @throws \RuntimeException When the stream was read and doesn't serve it.
     */
    public function assertUpdateStreamServes(int $streamId, string $packageElement): ?string
    {
        $attributes = $this->readAttributes(
            "/updatestreams/{$streamId}",
            "Update stream {$streamId}",
            ' Some plg_webservices_ars versions do not serve /updatestreams.'
        );

        if (\is_string($attributes)) {
            return $attributes;
        }

        $problems = self::streamMismatches($attributes, $packageElement);

        if ($problems === []) {
            return null;
        }

        throw new \RuntimeException(sprintf(
            'Update stream %d would not offer this release to sites running %s: %s. Nothing was published. '
            . 'Fix the stream in ARS (Akeeba Release System: Update Streams), then run cwm-ars-publish for this version again.',
            $streamId,
            $packageElement,
            implode('; ', $problems)
        ));
    }

    /**
     * Refuse to publish into an ARS category whose releases no stream serves.
     *
     * An update stream keeps an item only when the stream, the item, its release
     * and its category are all published (UpdateModel's query). An unpublished
     * category therefore empties the stream of every release in it, and the
     * check after publishing can only see that the entry is missing. cwmconnect
     * 2.0.0 went out that way, into a category unpublished when its Joomla 3
     * product was retired.
     *
     * As with {@see assertUpdateStreamServes()}, only a category that was read
     * and is unpublished stops the publish; a failed read warns.
     *
     * @return string|null A warning when the category couldn't be read or is
     *                     marked unsupported; null when it is fine.
     *
     * @throws \RuntimeException When the category is unpublished.
     */
    public function assertCategoryPublished(int $categoryId): ?string
    {
        $attributes = $this->readAttributes("/categories/{$categoryId}", "ARS category {$categoryId}");

        if (\is_string($attributes)) {
            return $attributes;
        }

        $name = sprintf("ARS category %d ('%s')", $categoryId, (string) ($attributes['title'] ?? '?'));

        if ((string) ($attributes['published'] ?? '') !== '1') {
            throw new \RuntimeException(sprintf(
                '%s is unpublished. An update stream leaves out every release in an unpublished category, so this '
                . 'one would be offered to no site. Nothing was published. Publish the category in ARS '
                . '(Akeeba Release System: Categories), then run cwm-ars-publish for this version again.',
                $name
            ));
        }

        // Not a filter the stream applies, but no category with live releases
        // carries it: it marks a retired product, as category 2 was.
        if ((string) ($attributes['is_supported'] ?? '1') === '0') {
            return sprintf(
                '%s is marked unsupported. That does not keep a release out of the update stream, but no category '
                . 'with live releases is unsupported, so check that ars.categoryId names the right one.',
                $name
            );
        }

        return null;
    }

    /**
     * One record's attributes from the API, or a warning saying why not.
     *
     * For the checks before the first write, where a failed read warns rather
     * than refuses: a 403, a 5xx, a body that isn't JSON:API, or no answer.
     *
     * @return array<string, mixed>|string The attributes, or a warning.
     */
    private function readAttributes(string $path, string $what, string $notFoundNote = ''): array|string
    {
        try {
            $response = $this->http->request('GET', $this->apiBase . $path, $this->headers());
        } catch (\Throwable $e) {
            return sprintf('%s could not be read (%s), so it was not checked.', $what, $e->getMessage());
        }

        if (!$response->isSuccess()) {
            return sprintf(
                '%s could not be read (HTTP %d), so it was not checked.%s',
                $what,
                $response->status,
                $response->status === 404 ? $notFoundNote : ''
            );
        }

        $attributes = $response->json()['data']['attributes'] ?? null;

        return \is_array($attributes) ? $attributes : sprintf('%s came back unreadable, so it was not checked.', $what);
    }

    /**
     * How an update stream's settings differ from the package that ships.
     *
     * ARS writes every entry from these: `element` as stored, `type` mapped from
     * `packages` to `package`, client 0 as `<client>site</client>`, and `folder`
     * when set. Joomla compares what is served exactly, so these are compared
     * exactly too: a stray space in the element misses on every site.
     *
     * @param  array<string, mixed> $stream The stream's attributes, as the API returns them.
     *
     * @return list<string> Empty when the stream serves the package.
     */
    public static function streamMismatches(array $stream, string $packageElement): array
    {
        $problems = [];
        $element  = (string) ($stream['element'] ?? '');
        $type     = (string) ($stream['type'] ?? '');
        $client   = (string) ($stream['client_id'] ?? '');
        $folder   = (string) ($stream['folder'] ?? '');

        if ($element !== $packageElement) {
            $problems[] = sprintf("its element is '%s', not '%s'", $element, $packageElement);
        }

        if ($type !== 'packages') {
            $problems[] = sprintf("its type is '%s', not 'packages'", $type);
        }

        if ($client !== '0') {
            $problems[] = sprintf('its client is %s, not 0 (site)', $client === '' ? 'unset' : $client);
        }

        if ($folder !== '') {
            $problems[] = sprintf("its folder is '%s', not empty", $folder);
        }

        if ((string) ($stream['published'] ?? '') !== '1') {
            $problems[] = 'it is unpublished';
        }

        return $problems;
    }

    /**
     * The id, ordering and security level of the release with exactly this version.
     *
     * `ordering` and `security` come back with the id because the update path
     * has to send them again to keep them — see the note in {@see upsertRelease}.
     * Reading them here keeps that to the one lookup the upsert already performs.
     * `security` is null when the API returns no such field, as an ARS without
     * CWM's fork does.
     *
     * @return array{id: int, ordering: int, security: ?int}|null
     */
    public function findRelease(int $categoryId, string $version): ?array
    {
        $query = http_build_query([
            'category_id' => $categoryId,
            'search'      => $version,
            'page'        => ['limit' => self::PAGE_LIMIT],
        ]);

        $rows = $this->readList("/releases?{$query}", 'releases');

        foreach ($rows as $row) {
            $attributes = $row['attributes'] ?? [];

            if (($attributes['version'] ?? null) === $version) {
                return [
                    'id'       => (int) $attributes['id'],
                    'ordering' => (int) ($attributes['ordering'] ?? 0),
                    // The API returns the column as a string, such as "3".
                    'security' => isset($attributes['security']) && is_numeric($attributes['security'])
                        ? (int) $attributes['security']
                        : null,
                ];
            }
        }

        return null;
    }

    /**
     * The id of the download item pointing at this file name, or null.
     *
     * Matched on the exact basename of the item's URL (link items, which point
     * at GitHub download URLs whose path carries the tag and can be rewritten)
     * or on its filename (file items hosted in the ARS repository). A suffix
     * match would also claim `other-pkg_x-1.0.zip` when looking for
     * `pkg_x-1.0.zip`.
     */
    public function findItemId(int $releaseId, string $zipName): ?int
    {
        $query = http_build_query([
            'release_id' => $releaseId,
            'page'       => ['limit' => self::PAGE_LIMIT],
        ]);

        $rows = $this->readList("/items?{$query}", 'items');

        foreach ($rows as $row) {
            $attributes = $row['attributes'] ?? [];

            if (self::basename((string) ($attributes['url'] ?? '')) === $zipName
                || (string) ($attributes['filename'] ?? '') === $zipName) {
                return (int) $attributes['id'];
            }
        }

        return null;
    }

    /**
     * Reject a maturity ARS would silently rewrite.
     *
     * @throws \InvalidArgumentException
     */
    public static function assertMaturity(string $maturity): void
    {
        if (!\in_array($maturity, self::MATURITIES, true)) {
            throw new \InvalidArgumentException(sprintf(
                'ARS maturity must be one of %s, got "%s". ARS would silently store this as "beta", '
                . 'and Joomla hides beta updates from sites that have not opted into pre-release updates.',
                implode(', ', self::MATURITIES),
                $maturity
            ));
        }
    }

    /**
     * The number ARS stores for a security severity name.
     *
     * An unknown name is refused: a level nobody asked for would either flag an
     * ordinary update as a security release or hide one that is.
     *
     * @param  string $name none, low, medium, high or critical, in any case.
     *
     * @throws \InvalidArgumentException
     */
    public static function securityLevel(string $name): int
    {
        $level = self::SECURITY_LEVELS[strtolower(trim($name))] ?? null;

        if ($level === null) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown ARS security level "%s". Use one of %s.',
                $name,
                implode(', ', array_keys(self::SECURITY_LEVELS))
            ));
        }

        return $level;
    }

    /**
     * The name of a stored security severity, for messages.
     */
    public static function securityName(int $level): string
    {
        return (string) (array_search($level, self::SECURITY_LEVELS, true) ?: "level {$level}");
    }

    /**
     * Reject release notes that are plainly still Markdown.
     *
     * ARS renders this field as HTML. Proclaim 10.3.6's download page shipped
     * with literal `##` and `**` markers and the entire changelog on one line
     * because the conversion step was skipped, and nothing about the publish
     * reported a problem.
     *
     * The test is deliberately narrow — Markdown block markers present AND no
     * HTML element anywhere — so it catches "forgot to render" without
     * second-guessing hand-written HTML that happens to contain an asterisk.
     * Empty notes are allowed: a release with none is a choice, not a mistake.
     *
     * @throws \InvalidArgumentException
     */
    public static function assertRenderedNotes(string $notes): void
    {
        if (trim($notes) === '' || preg_match('/<[a-z][a-z0-9]*\b[^>]*>/i', $notes) === 1) {
            return;
        }

        // Leading #/*/- at the start of a line, or a [link](url) span.
        $markdown = preg_match('/^\s{0,3}(#{1,6}\s|[*+-]\s|\d+\.\s)/m', $notes) === 1
            || preg_match('/\[[^]]+]\([^)]+\)/', $notes) === 1
            || preg_match('/\*\*[^*]+\*\*/', $notes) === 1;

        if ($markdown) {
            throw new \InvalidArgumentException(
                'ARS release notes must be HTML, and these look like unrendered Markdown. ARS renders the '
                . 'field verbatim, so the download page would show the "##" and "**" markers literally with '
                . 'the changelog collapsed onto one line (this is what shipped on Proclaim 10.3.6). '
                . 'Convert first — scripts/render-notes.php reads Markdown on stdin and writes the HTML '
                . 'fragment ARS expects.'
            );
        }
    }

    /**
     * Reject a changelog URL Joomla could not fetch.
     *
     * Empty means none is sent. Anything else is advertised to every site that
     * is offered the update, so a relative path or another scheme would fail
     * there, where nobody sees why.
     *
     * @throws \InvalidArgumentException
     */
    public static function assertChangelogUrl(string $url): void
    {
        if ($url === '') {
            return;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (filter_var($url, FILTER_VALIDATE_URL) === false || !\in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException(
                'changelog.url must be an absolute http(s) URL to the project\'s Joomla changelog XML, such as '
                . 'https://raw.githubusercontent.com/<owner>/<repo>/main/build/<name>-changelog.xml. ARS '
                . 'advertises it as the update\'s <changelogurl>, which Joomla fetches for its Changelog popup.'
            );
        }
    }

    /**
     * Reject an environments value that would produce unusable update XML.
     *
     * @param  mixed $environments
     *
     * @throws \InvalidArgumentException
     */
    public static function assertEnvironments(mixed $environments): void
    {
        $valid = \is_array($environments)
            && $environments !== []
            && array_reduce(
                $environments,
                static fn (bool $ok, mixed $id): bool => $ok
                    && (\is_int($id) || (\is_string($id) && ctype_digit(trim($id)))),
                true
            );

        if (!$valid) {
            throw new \InvalidArgumentException(
                'ars.environments must be a non-empty array of ARS environment ids. Publishing an item '
                . 'without environments makes ARS derive php_minimum and targetplatform from nothing, '
                . 'which blocks the update on every real site (Proclaim 10.3.4-10.4.0 shipped this way). '
                . 'Copy the ids from a known-good item: GET {endpoint}/api/index.php/v1/ars/items and read '
                . 'its "environments" attribute — the /environments endpoint 404s.'
            );
        }
    }

    /**
     * GET a list endpoint and return its `data` rows.
     *
     * A non-2xx response, or a body that is not the expected envelope, is an
     * error rather than an empty list. The whole point: "I could not read the
     * releases" and "there are no releases" lead to opposite actions, and
     * since ARS 7.5.0 the first has become a live possibility for a token
     * that used to work (AssertApiAccess now requires core.manage).
     *
     * @return list<array<string, mixed>>
     */
    private function readList(string $path, string $what): array
    {
        $response = $this->http->request('GET', $this->apiBase . $path, $this->headers());

        if (!$response->isSuccess()) {
            throw new \RuntimeException($this->describeFailure("Could not read ARS {$what}", $response));
        }

        $decoded = $response->json();

        if ($decoded === null || !\array_key_exists('data', $decoded) || !\is_array($decoded['data'])) {
            throw new \RuntimeException(
                "Unexpected response reading ARS {$what}: no \"data\" array. "
                . 'Refusing to treat an unreadable response as "no results", because that would publish a '
                . 'duplicate. Body: ' . self::excerpt($response->body)
            );
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = array_values(array_filter($decoded['data'], is_array(...)));

        return $rows;
    }

    /**
     * Express a release's dates in the API user's time zone.
     *
     * ARS reads a bare datetime sent through the API as the token user's local
     * time and stores it in UTC, so a UTC value sent as-is would land shifted
     * by that user's offset. With no zone configured, values go out unchanged.
     *
     * Only a "Y-m-d H:i:s" value is converted; an empty or zero date passes
     * through. Anything else is refused rather than sent, because ARS would
     * shift it without a word. One UTC hour a year, the one a fall-back
     * repeats in local time, may still be stored an hour off: that local time
     * occurs twice, and ARS has to pick one.
     *
     * @param  array<string, mixed> $record A release, its dates in UTC.
     *
     * @return array<string, mixed>
     */
    private function inUserTime(array $record): array
    {
        if ($this->userTimezone === null) {
            return $record;
        }

        foreach (self::USER_TIME_FIELDS as $field) {
            $value = $record[$field] ?? null;

            if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
                continue;
            }

            $utc = \is_string($value)
                ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'))
                : false;

            if ($utc === false || $utc->format('Y-m-d H:i:s') !== $value) {
                throw new \UnexpectedValueException(sprintf(
                    'Release %s is %s, not a "Y-m-d H:i:s" UTC time. Refusing to send it: ARS would read it '
                    . 'in the API user\'s time zone and store a shifted date.',
                    $field,
                    var_export($value, true)
                ));
            }

            $record[$field] = $utc->setTimezone($this->userTimezone)->format('Y-m-d H:i:s');
        }

        return $record;
    }

    /**
     * Send a write request, failing loudly on a non-2xx status.
     *
     * @param array<string, mixed> $payload
     */
    private function send(string $method, string $path, array $payload): HttpResponse
    {
        $body = json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);

        $response = $this->http->request(
            $method,
            $this->apiBase . $path,
            $this->headers(['Content-Type' => 'application/json']),
            $body
        );

        if (!$response->isSuccess()) {
            throw new \RuntimeException($this->describeFailure("ARS {$method} {$path} failed", $response));
        }

        return $response;
    }

    /**
     * Pull the new record's id out of a create response.
     */
    private function idFromWriteResponse(HttpResponse $response, string $what): int
    {
        $decoded = $response->json();
        $id      = (int) ($decoded['data']['attributes']['id'] ?? 0);

        if ($id <= 0) {
            throw new \RuntimeException(
                "ARS accepted the {$what} but returned no id. Body: " . self::excerpt($response->body)
            );
        }

        return $id;
    }

    /**
     * Build an error message that names the likely cause.
     *
     * 401/403 gets spelled out because the 7.5.0 hardening makes it the most
     * probable new failure on a previously working setup, and "403" on its
     * own sends people looking at their token rather than at the category
     * permissions that actually changed.
     */
    private function describeFailure(string $prefix, HttpResponse $response): string
    {
        $message = "{$prefix} (HTTP {$response->status}).";

        if ($response->status === 401 || $response->status === 403) {
            $message .= ' Since ARS 7.5.0 the JSON:API enforces the component permissions: the token'
                . ' user needs "core.manage" on com_ars, plus "core.create"/"core.edit" on the target'
                . ' category. Check Users -> Manage -> the API user, and com_ars -> Options ->'
                . ' Permissions for that category.';
        }

        if ($response->status === 406) {
            $message .= ' Joomla answers 406 unless the request asks for application/vnd.api+json.';
        }

        return $message . ' Body: ' . self::excerpt($response->body);
    }

    /**
     * @param  array<string, string> $extra
     *
     * @return array<string, string>
     */
    private function headers(array $extra = []): array
    {
        return [
            'X-Joomla-Token' => $this->apiToken,
            'Accept'         => 'application/vnd.api+json',
        ] + $extra;
    }

    /**
     * The file name part of a URL, ignoring any query string.
     */
    private static function basename(string $url): string
    {
        $path = parse_url($url, \PHP_URL_PATH);

        if (!\is_string($path) || $path === '') {
            $path = $url;
        }

        $segments = explode('/', $path);

        return (string) end($segments);
    }

    /**
     * Trim a response body for an error message — ARS can answer with a full
     * HTML error page, and that should not become the exception text.
     */
    private static function excerpt(string $body, int $max = 400): string
    {
        $body = trim(preg_replace('/\s+/', ' ', $body) ?? $body);

        if ($body === '') {
            return '(empty)';
        }

        return \strlen($body) <= $max ? $body : substr($body, 0, $max) . '…';
    }
}
