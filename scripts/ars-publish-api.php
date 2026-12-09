<?php

declare(strict_types=1);

/**
 * The ARS API half of `cwm-ars-publish`.
 *
 * scripts/ars-publish.sh still owns everything that is genuinely shell work
 * — reading the config, getting the token out of 1Password, asking `gh` about
 * the release asset, rendering the notes — and hands the result here. This
 * script turns that into the two upserts and nothing else, so the
 * create-or-update decisions live in {@see ArsPublisher} where the test suite
 * can reach them, rather than in a curl pipeline that can only be exercised
 * by publishing something.
 *
 * ## Why the environment rather than arguments
 *
 * The API token arrives in `CWM_ARS_TOKEN`. Command-line arguments are world
 * readable through `ps` on a shared machine or CI runner; the environment of
 * another user's process is not. The remaining values come the same way for
 * consistency and to avoid a second layer of shell quoting around release
 * notes that contain arbitrary Markdown.
 *
 * Everything else is read from cwm-build.config.json directly.
 *
 * Exit codes:
 *   0  published
 *   1  a required value was missing, or ARS rejected the publish
 *
 * @license GPL-2.0-or-later
 */

require_once __DIR__ . '/../src/Config/ProjectConfig.php';
require_once __DIR__ . '/../src/Http/HttpResponse.php';
require_once __DIR__ . '/../src/Http/HttpTransport.php';
require_once __DIR__ . '/../src/Http/StreamTransport.php';
require_once __DIR__ . '/../src/Release/ArsPublisher.php';
require_once __DIR__ . '/../src/Release/UpdateStreamVerifier.php';

use CWM\BuildTools\Config\ProjectConfig;
use CWM\BuildTools\Http\StreamTransport;
use CWM\BuildTools\Release\ArsPublisher;
use CWM\BuildTools\Release\UpdateStreamVerifier;

/**
 * Read a required environment variable, or fail with a message naming it.
 */
function requiredEnv(string $name): string
{
    $value = getenv($name);

    if ($value === false || trim($value) === '') {
        fwrite(\STDERR, "Error: {$name} is not set. This script is called by scripts/ars-publish.sh,\n");
        fwrite(\STDERR, "       which assembles the values it needs; it is not meant to be run by hand.\n");
        exit(1);
    }

    return $value;
}

function optionalEnv(string $name, string $default = ''): string
{
    $value = getenv($name);

    return ($value === false || $value === '') ? $default : $value;
}

try {
    $config = ProjectConfig::loadFromCwd();

    $endpoint     = (string) $config->get('ars.endpoint', '');
    $categoryId   = (int) $config->get('ars.categoryId', 0);
    $updateStream = (int) $config->get('ars.updateStreamId', 0);
    $environments = $config->get('ars.environments');

    if ($endpoint === '' || $categoryId <= 0 || $updateStream <= 0) {
        fwrite(\STDERR, "Error: ars.endpoint, ars.categoryId and ars.updateStreamId are required in cwm-build.config.json\n");
        exit(1);
    }

    // Fails before the first request rather than after the release exists.
    ArsPublisher::assertEnvironments($environments);

    // What Joomla's Extensions → Update screen shows as the changelog; without
    // it ARS advertises the HTML download page, which Joomla cannot read.
    $changelogUrl = trim((string) $config->get('changelog.url', ''));
    ArsPublisher::assertChangelogUrl($changelogUrl);

    // ARS reads the release date in the token user's time zone; a bad name
    // fails here, before the first request.
    $timezone = ArsPublisher::userTimezone($config->get('ars.timezone'));

    $version   = requiredEnv('CWM_ARS_VERSION');
    $zipName   = requiredEnv('CWM_ARS_ZIP_NAME');
    $token     = requiredEnv('CWM_ARS_TOKEN');
    $publisher = new ArsPublisher($endpoint, $token, new StreamTransport(), $timezone);

    $release = [
        'category_id'       => $categoryId,
        'version'           => $version,
        'alias'             => requiredEnv('CWM_ARS_ALIAS'),
        'maturity'          => requiredEnv('CWM_ARS_MATURITY'),
        'notes'             => optionalEnv('CWM_ARS_NOTES_HTML'),
        'created'           => optionalEnv('CWM_ARS_RELEASE_DATE'),
        'published'         => 1,
        'access'            => 1,
        'show_unauth_links' => 0,
        'redirect_unauth'   => '',
        'language'          => '*',
    ];

    if ($changelogUrl !== '') {
        $release['changelog_url'] = $changelogUrl;
    }

    // Without a level, a new release takes ARS's default (None) and an update
    // keeps the level it has (ArsPublisher::upsertRelease()).
    $securityName   = optionalEnv('CWM_ARS_SECURITY');
    $securitySource = optionalEnv('CWM_ARS_SECURITY_SOURCE', '-s');

    if ($securityName !== '') {
        $release['security'] = ArsPublisher::securityLevel($securityName);
    }

    $title = preg_replace('/\.zip$/', '', $zipName) ?? $zipName;

    $item = [
        'title'             => $title,
        'alias'             => $title,
        'description'       => optionalEnv('CWM_ARS_ITEM_DESCRIPTION', $title),
        // `ars.hosting: "ars"` serves the zip from the ARS repository (behind the
        // category's access level / download ID); the default links to GitHub.
        'type'              => optionalEnv('CWM_ARS_ITEM_TYPE', 'link') === 'file' ? 'file' : 'link',
        'url'               => optionalEnv('CWM_ARS_ITEM_TYPE', 'link') === 'file' ? '' : requiredEnv('CWM_ARS_DOWNLOAD_URL'),
        'filename'          => optionalEnv('CWM_ARS_ITEM_TYPE', 'link') === 'file' ? $zipName : '',
        'updatestream'      => $updateStream,
        'md5'               => optionalEnv('CWM_ARS_MD5'),
        'sha1'              => optionalEnv('CWM_ARS_SHA1'),
        'sha256'            => optionalEnv('CWM_ARS_SHA256'),
        'sha384'            => optionalEnv('CWM_ARS_SHA384'),
        'sha512'            => optionalEnv('CWM_ARS_SHA512'),
        'filesize'          => (int) optionalEnv('CWM_ARS_FILESIZE', '0'),
        'published'         => 1,
        'access'            => 1,
        'show_unauth_links' => 0,
        'redirect_unauth'   => '',
        'language'          => '*',
        'environments'      => $environments,
    ];

    // Before the first write, like the stream check below: an unpublished
    // category keeps every release in it out of the update stream.
    $categoryWarning = $publisher->assertCategoryPublished($categoryId);

    if ($categoryWarning === null) {
        printf("ARS category %d is published.\n", $categoryId);
    } else {
        fwrite(\STDERR, "Warning: {$categoryWarning}\n");
    }

    // Before the first write: a stream serving the wrong extension publishes a
    // release no site is offered, and its first release is where that happens.
    $packageManifest = (string) $config->get('manifests.package', '');
    $packageElement  = $packageManifest === ''
        ? null
        : UpdateStreamVerifier::packageElementFromManifest((getcwd() ?: '.') . '/' . $packageManifest);

    if ($packageElement === null) {
        echo "Update stream not checked: manifests.package is not a package manifest.\n";
    } else {
        $streamWarning = $publisher->assertUpdateStreamServes($updateStream, $packageElement);

        if ($streamWarning === null) {
            printf("Update stream %d serves %s.\n", $updateStream, $packageElement);
        } else {
            fwrite(\STDERR, "Warning: {$streamWarning}\n");
        }
    }

    $result = $publisher->publish($release, $item);

    printf(
        "Release %s (ID: %d).\n",
        $result['releaseCreated'] ? 'created' : 'updated',
        $result['releaseId']
    );
    printf(
        "Download item %s (ID: %d).\n",
        $result['itemCreated'] ? 'created' : 'updated',
        $result['itemId']
    );
    printf(
        "  ARS Release: %s/index.php?option=com_ars&view=items&release_id=%d\n",
        rtrim($endpoint, '/'),
        $result['releaseId']
    );

    // Read back rather than trusted: an ARS without CWM's fork has no such field
    // and drops it without a word, and a level kept from before is worth seeing.
    if (\array_key_exists('security', $release) || !$result['releaseCreated']) {
        $stored = $publisher->findRelease($categoryId, $version)['security'] ?? null;

        if (!\array_key_exists('security', $release)) {
            printf("  Security: %s (kept)\n", $stored === null ? 'not reported by ARS' : ArsPublisher::securityName($stored));
        } elseif ($stored === $release['security']) {
            printf("  Security: %s (from %s)\n", ArsPublisher::securityName($stored), $securitySource);
        } else {
            fwrite(\STDERR, sprintf(
                "Warning: asked for security level %s (from %s), but ARS reports %s. This ARS may not have\n"
                . "         CWM's security field; set the level on the release by hand.\n",
                ArsPublisher::securityName($release['security']),
                $securitySource,
                $stored === null ? 'none at all' : ArsPublisher::securityName($stored)
            ));
        }
    }

    // A new release takes the current time whatever is sent; an update stores
    // the date sent, read in the token user's time zone.
    if ($timezone === null && !$result['releaseCreated'] && $release['created'] !== '') {
        fwrite(\STDERR, "Warning: ars.timezone is not set, so the release date went to ARS as UTC. ARS reads it in\n");
        fwrite(\STDERR, "         the API token user's time zone; unless that is UTC, the date is now off by its offset.\n");
        fwrite(\STDERR, "         Set ars.timezone in cwm-build.config.json to that user's time zone and publish again.\n");
    }

    exit(0);
} catch (\InvalidArgumentException $e) {
    fwrite(\STDERR, "Error: {$e->getMessage()}\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(\STDERR, "Error: {$e->getMessage()}\n");
    exit(1);
}
