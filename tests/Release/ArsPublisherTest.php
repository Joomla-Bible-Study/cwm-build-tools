<?php

declare(strict_types=1);

namespace CWM\BuildTools\Tests\Release;

use CWM\BuildTools\Http\HttpResponse;
use CWM\BuildTools\Http\HttpTransport;
use CWM\BuildTools\Release\ArsPublisher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every write ArsPublisher makes lands on a live public download page and
 * reports success either way, so these tests are about the decisions rather
 * than the plumbing: does it update the release that exists, refuse to guess
 * when it cannot read, and reject the two values ARS silently rewrites.
 *
 * Response shapes are taken from akeeba/release-system 7.5.0's
 * api/src/View/{Releases,Items}/JsonapiView.php.
 */
final class ArsPublisherTest extends TestCase
{
    private const ENDPOINT = 'https://example.org';

    #[Test]
    public function existing_release_is_updated_not_duplicated(): void
    {
        $http = new FakeTransport([
            self::releaseList([['id' => 42, 'version' => '1.2.0']]),
            self::ok(['data' => ['attributes' => ['id' => 42]]]),
        ]);

        $result = self::publisher($http)->upsertRelease(self::release('1.2.0'));

        self::assertSame(['id' => 42, 'created' => false], $result);
        self::assertSame('PATCH', $http->calls[1]['method']);
        self::assertStringContainsString('/releases/42', $http->calls[1]['url']);
    }

    #[Test]
    public function absent_release_is_created(): void
    {
        $http = new FakeTransport([
            self::releaseList([]),
            self::releaseList([['id' => 5, 'version' => '1.1.0', 'ordering' => 3]]),
            self::ok(['data' => ['attributes' => ['id' => 77]]]),
        ]);

        $result = self::publisher($http)->upsertRelease(self::release('1.2.0'));

        self::assertSame(['id' => 77, 'created' => true], $result);
        self::assertSame('POST', $http->calls[2]['method']);
    }

    #[Test]
    public function a_new_release_is_ordered_below_the_category_minimum(): void
    {
        // ARS reads "latest" as the lowest ordering in the category, so the
        // new release has to land under every sibling or the Latest Releases
        // page keeps showing the old one.
        $http = new FakeTransport([
            self::releaseList([]),
            self::releaseList([
                ['id' => 5, 'version' => '1.0.0', 'ordering' => 9],
                ['id' => 6, 'version' => '1.1.0', 'ordering' => 4],
            ]),
            self::ok(['data' => ['attributes' => ['id' => 77]]]),
        ]);

        self::publisher($http)->upsertRelease(self::release('1.2.0'));

        $sent = json_decode((string) $http->calls[2]['body'], true);

        self::assertSame(3, $sent['ordering']);
    }

    #[Test]
    public function a_new_release_in_an_empty_category_leaves_room_below_itself(): void
    {
        // Starting at 0 would work once and then wedge: the next release has
        // nowhere lower to go, because ordering is unsigned.
        $http = new FakeTransport([
            self::releaseList([]),
            self::releaseList([]),
            self::ok(['data' => ['attributes' => ['id' => 77]]]),
        ]);

        self::publisher($http)->upsertRelease(self::release('1.2.0'));

        $sent = json_decode((string) $http->calls[2]['body'], true);

        self::assertSame(1, $sent['ordering']);
    }

    #[Test]
    public function a_category_already_pinned_at_zero_is_refused_not_tied(): void
    {
        // Publishing a second release at 0 is the actual bug: they tie for the
        // minimum and ARS shows whichever row the database returns last.
        $http = new FakeTransport([
            self::releaseList([]),
            self::releaseList([['id' => 5, 'version' => '1.1.0', 'ordering' => 0]]),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/ordering 0.*no room/s');

        self::publisher($http)->upsertRelease(self::release('1.2.0'));
    }

    #[Test]
    public function a_truncated_category_read_is_refused_not_guessed_at(): void
    {
        // A minimum taken from part of a category is not a minimum. Placing
        // the release above an unseen sibling would leave it not-latest, and
        // the publish would report success anyway.
        $full = array_map(
            static fn (int $n): array => ['id' => $n, 'version' => "0.0.{$n}", 'ordering' => $n + 1],
            range(1, 200)
        );

        $http = new FakeTransport([
            self::releaseList([]),
            self::releaseList($full),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/full 200-row page/');

        self::publisher($http)->upsertRelease(self::release('1.2.0'));
    }

    #[Test]
    public function updating_a_release_keeps_the_ordering_it_already_has(): void
    {
        // release.xml gives ordering default="0" and the form fills defaults
        // for absent fields, so omitting it on a PATCH is not "leave alone" —
        // it drags that release to the front of its category. Re-publishing
        // 10.3.1 to fix its notes must not make it the latest release.
        $http = new FakeTransport([
            self::releaseList([['id' => 42, 'version' => '1.2.0', 'ordering' => 12]]),
            self::ok(['data' => ['attributes' => ['id' => 42]]]),
        ]);

        self::publisher($http)->upsertRelease(self::release('1.2.0'));

        $sent = json_decode((string) $http->calls[1]['body'], true);

        self::assertSame('PATCH', $http->calls[1]['method']);
        self::assertSame(12, $sent['ordering']);
    }

    #[Test]
    public function an_explicit_ordering_from_the_caller_is_respected(): void
    {
        $http = new FakeTransport([
            self::releaseList([]),
            self::ok(['data' => ['attributes' => ['id' => 77]]]),
        ]);

        self::publisher($http)->upsertRelease(self::release('1.2.0', ['ordering' => 42]));

        // No category read: the caller decided, so there is nothing to look up.
        $sent = json_decode((string) $http->calls[1]['body'], true);

        self::assertSame(42, $sent['ordering']);
    }

    #[Test]
    public function a_stream_that_serves_the_package_passes(): void
    {
        $http = new FakeTransport([self::ok(['data' => ['attributes' => self::stream()]])]);

        self::assertNull(self::publisher($http)->assertUpdateStreamServes(6, 'pkg_example'));
        self::assertSame('GET', $http->calls[0]['method']);
        self::assertStringEndsWith('/updatestreams/6', $http->calls[0]['url']);
    }

    #[Test]
    public function a_stream_for_another_extension_is_refused_before_anything_is_written(): void
    {
        // Stream 3 served com_churchdirectory, a component for the admin, until
        // it was fixed by hand. Every cwmconnect site has pkg_cwmconnect.
        $http = new FakeTransport([self::ok(['data' => ['attributes' => self::stream([
            'element'   => 'com_churchdirectory',
            'type'      => 'components',
            'client_id' => '1',
            'published' => '0',
        ])]])]);

        try {
            self::publisher($http)->assertUpdateStreamServes(3, 'pkg_example');
            self::fail('Published into a stream that serves another extension.');
        } catch (\RuntimeException $e) {
            foreach (["element is 'com_churchdirectory'", "type is 'components'", 'client is 1', 'unpublished', 'Nothing was published', 'Update Streams'] as $part) {
                self::assertStringContainsString($part, $e->getMessage());
            }
        }

        self::assertCount(1, $http->calls, 'Only the read went out.');
    }

    #[Test]
    public function stream_settings_are_compared_exactly(): void
    {
        // Joomla compares what the stream serves exactly, so a stray character
        // or space misses on every site.
        foreach ([' │ pkg_example', 'pkg_example ', ' pkg_example'] as $element) {
            self::assertCount(1, ArsPublisher::streamMismatches(self::stream(['element' => $element]), 'pkg_example'), var_export($element, true));
        }

        self::assertCount(1, ArsPublisher::streamMismatches(self::stream(['folder' => 'system']), 'pkg_example'));
        self::assertSame([], ArsPublisher::streamMismatches(self::stream(['client_id' => 0, 'published' => 1, 'folder' => null]), 'pkg_example'));
    }

    #[Test]
    public function a_stream_that_cannot_be_read_warns_rather_than_refuses(): void
    {
        // In cwm-release this runs after the GitHub release is out. Refusing on
        // a failed read would end a release half done for no known fault.
        foreach ([404, 403, 500] as $status) {
            $warning = self::publisher(new FakeTransport([new HttpResponse($status, '{}')]))->assertUpdateStreamServes(6, 'pkg_example');

            self::assertIsString($warning);
            self::assertStringContainsString("HTTP {$status}", $warning);
        }

        self::assertStringContainsString(
            'plg_webservices_ars',
            (string) self::publisher(new FakeTransport([new HttpResponse(404, '{}')]))->assertUpdateStreamServes(6, 'pkg_example')
        );
        self::assertStringContainsString(
            'unreadable',
            (string) self::publisher(new FakeTransport([new HttpResponse(200, '<html>maintenance</html>')]))->assertUpdateStreamServes(6, 'pkg_example')
        );

        $unreachable = new class () implements HttpTransport {
            public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
            {
                throw new \RuntimeException('Could not resolve host');
            }
        };

        self::assertStringContainsString('Could not resolve host', (string) self::publisher($unreachable)->assertUpdateStreamServes(6, 'pkg_example'));
    }

    #[Test]
    public function a_published_category_passes(): void
    {
        $http = new FakeTransport([self::ok(['data' => ['attributes' => self::category()]])]);

        self::assertNull(self::publisher($http)->assertCategoryPublished(7));
        self::assertSame('GET', $http->calls[0]['method']);
        self::assertStringEndsWith('/categories/7', $http->calls[0]['url']);
    }

    #[Test]
    public function an_unpublished_category_is_refused_before_anything_is_written(): void
    {
        // cwmconnect 2.0.0 went into a category unpublished since its Joomla 3
        // product was retired, and the update stream left the release out.
        foreach (['0', '-2'] as $state) {
            $http = new FakeTransport([self::ok(['data' => ['attributes' => self::category([
                'id'           => 2,
                'title'        => 'Connect',
                'published'    => $state,
                'is_supported' => '0',
            ])]])]);

            try {
                self::publisher($http)->assertCategoryPublished(2);
                self::fail("Published into a category whose state is {$state}.");
            } catch (\RuntimeException $e) {
                foreach (["ARS category 2 ('Connect') is unpublished", 'Nothing was published', 'Categories'] as $part) {
                    self::assertStringContainsString($part, $e->getMessage());
                }
            }

            self::assertCount(1, $http->calls, 'Only the read went out.');
        }
    }

    #[Test]
    public function an_unsupported_category_only_warns(): void
    {
        // The stream doesn't filter on it, but no live category carries it.
        $warning = self::publisher(new FakeTransport([self::ok(['data' => ['attributes' => self::category(['is_supported' => '0'])]])]))
            ->assertCategoryPublished(7);

        self::assertIsString($warning);
        self::assertStringContainsString('unsupported', $warning);
        self::assertStringContainsString('ars.categoryId', $warning);
    }

    #[Test]
    public function a_category_that_cannot_be_read_warns_rather_than_refuses(): void
    {
        foreach ([404, 403, 500] as $status) {
            $warning = self::publisher(new FakeTransport([new HttpResponse($status, '{}')]))->assertCategoryPublished(7);

            self::assertIsString($warning);
            self::assertStringContainsString("ARS category 7 could not be read (HTTP {$status})", $warning);
        }

        self::assertStringContainsString(
            'unreadable',
            (string) self::publisher(new FakeTransport([new HttpResponse(200, '<html>maintenance</html>')]))->assertCategoryPublished(7)
        );
    }

    #[Test]
    public function security_levels_are_the_five_ars_stores(): void
    {
        self::assertSame(0, ArsPublisher::securityLevel('none'));
        self::assertSame(1, ArsPublisher::securityLevel('Low'));
        self::assertSame(2, ArsPublisher::securityLevel('medium'));
        self::assertSame(3, ArsPublisher::securityLevel('HIGH'));
        self::assertSame(4, ArsPublisher::securityLevel('critical'));
        self::assertSame('high', ArsPublisher::securityName(3));
        self::assertSame('none', ArsPublisher::securityName(0));

        // The same refusals as lib/ars.sh's cwm_ars_security_level().
        foreach (['severe', '', '3', 'none!'] as $name) {
            try {
                ArsPublisher::securityLevel($name);
                self::fail('Accepted ' . var_export($name, true) . '.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('none, low, medium, high, critical', $e->getMessage());
            }
        }
    }

    #[Test]
    public function an_update_keeps_the_security_level_it_already_has(): void
    {
        // ARS gives a field the PATCH leaves out its form default, None, so a
        // re-publish to correct the notes would unflag a security release.
        $http = new FakeTransport([
            self::releaseList([['id' => 42, 'version' => '1.2.0', 'ordering' => 9, 'security' => '3']]),
            self::ok(['data' => ['attributes' => ['id' => 42]]]),
        ]);

        self::publisher($http)->upsertRelease(self::release('1.2.0'));

        $sent = json_decode((string) $http->calls[1]['body'], true);

        self::assertSame(3, $sent['security']);
    }

    #[Test]
    public function an_explicit_level_replaces_the_one_a_release_has(): void
    {
        // None is 0, and still has to be sent: it is how a level is taken off.
        foreach (['critical' => 4, 'none' => 0] as $name => $level) {
            $http = new FakeTransport([
                self::releaseList([['id' => 42, 'version' => '1.2.0', 'ordering' => 9, 'security' => '3']]),
                self::ok(['data' => ['attributes' => ['id' => 42]]]),
            ]);

            self::publisher($http)->upsertRelease(
                self::release('1.2.0', ['security' => ArsPublisher::securityLevel($name)])
            );

            $sent = json_decode((string) $http->calls[1]['body'], true);

            self::assertSame($level, $sent['security'], "-s {$name}");
        }
    }

    #[Test]
    public function an_ars_without_the_security_field_is_never_sent_one(): void
    {
        // An ARS without CWM's fork returns no such attribute. Sending null, or
        // inventing a level, would be worse than leaving it out.
        $http = new FakeTransport([
            self::releaseList([['id' => 42, 'version' => '1.2.0', 'ordering' => 9]]),
            self::ok(['data' => ['attributes' => ['id' => 42]]]),
        ]);

        self::publisher($http)->upsertRelease(self::release('1.2.0'));

        $sent = json_decode((string) $http->calls[1]['body'], true);

        self::assertArrayNotHasKey('security', $sent);
    }

    #[Test]
    public function a_new_release_is_sent_a_level_only_when_one_is_given(): void
    {
        foreach ([null, 3] as $level) {
            $http = new FakeTransport([
                self::releaseList([]),
                self::releaseList([['id' => 5, 'version' => '1.1.0', 'ordering' => 300]]),
                self::ok(['data' => ['attributes' => ['id' => 77]]]),
            ]);

            $release = $level === null ? self::release('1.2.0') : self::release('1.2.0', ['security' => $level]);

            self::publisher($http)->upsertRelease($release);

            $sent = json_decode((string) $http->calls[2]['body'], true);

            if ($level === null) {
                self::assertArrayNotHasKey('security', $sent, 'Without a level, ARS applies its default.');
            } else {
                self::assertSame($level, $sent['security']);
            }
        }
    }

    #[Test]
    public function reorder_numbers_newest_first_in_strides(): void
    {
        // Newest gets the lowest ordering because that is what ARS reads as
        // "latest"; the gaps are what later publishes are placed into.
        $http = new FakeTransport([
            self::releaseList([
                ['id' => 1, 'version' => '1.0.0', 'ordering' => 0, 'created' => '2026-01-01 00:00:00'],
                ['id' => 2, 'version' => '1.2.0', 'ordering' => 0, 'created' => '2026-03-01 00:00:00'],
                ['id' => 3, 'version' => '1.1.0', 'ordering' => 0, 'created' => '2026-02-01 00:00:00'],
            ]),
        ]);

        $result = self::publisher($http)->reorderCategory(7);

        self::assertSame(
            [
                ['id' => 2, 'version' => '1.2.0', 'from' => 0, 'to' => 100],
                ['id' => 3, 'version' => '1.1.0', 'from' => 0, 'to' => 200],
                ['id' => 1, 'version' => '1.0.0', 'from' => 0, 'to' => 300],
            ],
            $result['changes']
        );
    }

    #[Test]
    public function reorder_plans_without_writing_unless_applied(): void
    {
        $http = new FakeTransport([
            self::releaseList([
                ['id' => 1, 'version' => '1.0.0', 'ordering' => 0, 'created' => '2026-01-01 00:00:00'],
            ]),
        ]);

        $result = self::publisher($http)->reorderCategory(7);

        self::assertFalse($result['applied']);
        // The read, and nothing else.
        self::assertCount(1, $http->calls);
    }

    #[Test]
    public function reorder_writes_a_full_record_when_applied(): void
    {
        // A partial PATCH blanks whatever it omits to the form default, so the
        // renumber has to send the release back whole with ordering swapped.
        $http = new FakeTransport([
            self::releaseList([
                ['id' => 9, 'version' => '2.0.0', 'ordering' => 4, 'created' => '2026-01-01 00:00:00', 'notes' => '<p>x</p>'],
            ]),
            self::ok(['data' => ['attributes' => ['id' => 9]]]),
        ]);

        self::publisher($http, 'UTC')->reorderCategory(7, 100, true);

        self::assertSame('PATCH', $http->calls[1]['method']);
        self::assertStringContainsString('/releases/9', $http->calls[1]['url']);

        $sent = json_decode((string) $http->calls[1]['body'], true);

        self::assertSame(100, $sent['ordering']);
        self::assertSame('2.0.0', $sent['version']);
        self::assertSame('<p>x</p>', $sent['notes']);
    }

    #[Test]
    public function reorder_leaves_releases_that_are_already_right_alone(): void
    {
        $http = new FakeTransport([
            self::releaseList([
                ['id' => 2, 'version' => '1.1.0', 'ordering' => 100, 'created' => '2026-02-01 00:00:00'],
                ['id' => 1, 'version' => '1.0.0', 'ordering' => 200, 'created' => '2026-01-01 00:00:00'],
            ]),
        ]);

        $result = self::publisher($http, 'UTC')->reorderCategory(7, 100, true);

        self::assertSame([], $result['changes']);
        // No writes: the read is the only call.
        self::assertCount(1, $http->calls);
    }

    #[Test]
    public function reorder_refuses_a_stride_with_no_room_to_publish_into(): void
    {
        $http = new FakeTransport([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/no room to publish into/');

        self::publisher($http)->reorderCategory(7, 1);
    }

    #[Test]
    public function reorder_refuses_to_apply_without_the_users_time_zone(): void
    {
        // Every write sends the dates back, and ARS reads them in the token
        // user's zone, so without it each run would move every date again.
        $http = new FakeTransport([]);

        try {
            self::publisher($http)->reorderCategory(7, 100, true);
            self::fail('Applied without the user\'s time zone.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('ars.timezone', $e->getMessage());
        }

        self::assertCount(0, $http->calls, 'Refused before the category was read.');
    }

    #[Test]
    public function the_users_time_zone_must_be_an_iana_name(): void
    {
        self::assertNull(ArsPublisher::userTimezone(null));
        self::assertNull(ArsPublisher::userTimezone(''));
        self::assertSame('America/Chicago', ArsPublisher::userTimezone('America/Chicago')?->getName());
        self::assertSame('UTC', ArsPublisher::userTimezone('UTC')?->getName());

        // PHP parses the offset and the abbreviation as zones, but neither
        // follows daylight saving. The other two are not zones at all.
        foreach (['-06:00', 'CST', 'Mars/Olympus', 42] as $name) {
            try {
                ArsPublisher::userTimezone($name);
                self::fail('Accepted ' . var_export($name, true) . '.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('IANA', $e->getMessage());
            }
        }
    }

    #[Test]
    public function an_update_keeps_the_release_date_for_a_user_outside_utc(): void
    {
        $ars = self::chicagoArs();

        self::publisher($ars, 'America/Chicago')
            ->upsertRelease(self::release('1.2.0', ['created' => '2026-12-04 06:12:09']));

        self::assertSame('2026-12-04 06:12:09', $ars->releases[42]['created']);
    }

    #[Test]
    public function without_the_users_time_zone_an_update_shifts_the_date(): void
    {
        // The reported drift, which the fake has to reproduce for the test
        // above to mean anything: sent as UTC, the date is read as Chicago
        // time and stored six hours later in December.
        $ars = self::chicagoArs();

        self::publisher($ars)->upsertRelease(self::release('1.2.0', ['created' => '2026-12-04 06:12:09']));

        self::assertSame('2026-12-04 12:12:09', $ars->releases[42]['created']);
    }

    #[Test]
    public function reorder_keeps_every_date_however_often_it_runs(): void
    {
        // A winter date (UTC-6), a summer one (UTC-5), and a release never
        // modified. The second stride moves every release, so each is written
        // twice.
        $ars = new FakeArs(new \DateTimeZone('America/Chicago'), [
            ['id' => 1, 'category_id' => 7, 'version' => '1.0.0', 'ordering' => 1, 'created' => '2026-01-15 18:30:00', 'modified' => '2026-01-16 09:00:00'],
            ['id' => 2, 'category_id' => 7, 'version' => '1.1.0', 'ordering' => 2, 'created' => '2026-07-04 06:12:09', 'modified' => null],
            ['id' => 3, 'category_id' => 7, 'version' => '1.2.0', 'ordering' => 3, 'created' => '2026-12-04 06:12:09', 'modified' => '2026-12-04 06:12:09'],
        ]);
        $before    = $ars->releases;
        $publisher = self::publisher($ars, 'America/Chicago');

        $publisher->reorderCategory(7, 100, true);
        $publisher->reorderCategory(7, 50, true);

        foreach ($before as $id => $release) {
            self::assertSame($release['created'], $ars->releases[$id]['created'], "created of release {$id}");
            self::assertSame($release['modified'], $ars->releases[$id]['modified'], "modified of release {$id}");
        }

        // The renumbering went through too: newest first, at the last stride.
        self::assertSame(
            [1 => 150, 2 => 100, 3 => 50],
            array_map(static fn (array $release): int => $release['ordering'], $ars->releases)
        );
    }

    #[Test]
    public function a_date_in_an_unexpected_format_is_refused_before_any_write(): void
    {
        // ARS would read an ISO value in the user's zone all the same, so it
        // is refused rather than sent, and the release that is fine is held
        // back with it.
        $http = new FakeTransport([
            self::releaseList([
                ['id' => 1, 'version' => '1.0.0', 'ordering' => 5, 'created' => '2026-01-01 00:00:00'],
                ['id' => 2, 'version' => '1.1.0', 'ordering' => 6, 'created' => '2026-02-01T00:00:00+00:00'],
            ]),
        ]);

        try {
            self::publisher($http, 'America/Chicago')->reorderCategory(7, 100, true);
            self::fail('Sent a date that is not "Y-m-d H:i:s".');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('2026-02-01T00:00:00+00:00', $e->getMessage());
        }

        self::assertCount(1, $http->calls, 'Only the read went out.');
    }

    #[Test]
    public function an_empty_or_zero_date_goes_out_unchanged(): void
    {
        foreach (['', '0000-00-00 00:00:00'] as $date) {
            $http = new FakeTransport([
                self::releaseList([['id' => 42, 'version' => '1.2.0', 'ordering' => 9]]),
                self::ok(['data' => ['attributes' => ['id' => 42]]]),
            ]);

            self::publisher($http, 'America/Chicago')->upsertRelease(self::release('1.2.0', ['created' => $date]));

            $sent = json_decode((string) $http->calls[1]['body'], true);

            self::assertSame($date, $sent['created']);
        }
    }

    #[Test]
    public function version_match_is_exact_not_substring(): void
    {
        // ARS `search` substring-matches, so a search for 10.3.1 returns
        // 10.3.10 too. Picking the wrong row PATCHes over a different release.
        $http = new FakeTransport([
            self::releaseList([
                ['id' => 10, 'version' => '10.3.10'],
                ['id' => 11, 'version' => '10.3.1'],
            ]),
            self::ok(['data' => ['attributes' => ['id' => 11]]]),
        ]);

        $result = self::publisher($http)->upsertRelease(self::release('10.3.1'));

        self::assertSame(11, $result['id']);
    }

    #[Test]
    public function lookup_uses_bare_query_params_not_jsonapi_filter_syntax(): void
    {
        // ReleasesController::displayList maps the input key `category_id`.
        // Sent as filter[category_id] it arrives as a PHP array named
        // `filter`, the filter is silently not applied, and the match runs
        // against an arbitrary window of every release on the site.
        $http = new FakeTransport([
            self::releaseList([]),
            self::releaseList([['id' => 5, 'version' => '1.1.0', 'ordering' => 3]]),
            self::ok(['data' => ['attributes' => ['id' => 1]]]),
        ]);

        self::publisher($http)->upsertRelease(self::release('1.2.0'));

        $url = $http->calls[0]['url'];

        self::assertStringContainsString('category_id=7', $url);
        self::assertStringNotContainsString('filter', $url);
        // page[limit] raises the 20-row default; list[limit] is ignored.
        self::assertStringContainsString('page%5Blimit%5D=200', $url);
    }

    #[Test]
    public function forbidden_lookup_is_an_error_not_an_empty_result(): void
    {
        // The 7.5.0 hardening (AssertApiAccess) can 403 a token that used to
        // work. Treating that as "no such release" would publish a duplicate.
        $http = new FakeTransport([new HttpResponse(403, '{"errors":[{"code":403}]}')]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/core\.manage/');

        self::publisher($http)->upsertRelease(self::release('1.2.0'));
    }

    #[Test]
    public function unreadable_lookup_body_is_an_error_not_an_empty_result(): void
    {
        $http = new FakeTransport([new HttpResponse(200, '<html>maintenance</html>')]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/duplicate/');

        self::publisher($http)->upsertRelease(self::release('1.2.0'));
    }

    #[Test]
    public function a_406_names_the_accept_header(): void
    {
        $http = new FakeTransport([new HttpResponse(406, '')]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/vnd\.api\+json/');

        self::publisher($http)->upsertRelease(self::release('1.2.0'));
    }

    #[Test]
    public function requests_carry_the_token_and_jsonapi_accept_header(): void
    {
        $http = new FakeTransport([
            self::releaseList([]),
            self::releaseList([['id' => 5, 'version' => '1.1.0', 'ordering' => 3]]),
            self::ok(['data' => ['attributes' => ['id' => 1]]]),
        ]);

        self::publisher($http)->upsertRelease(self::release('1.2.0'));

        self::assertSame('secret-token', $http->calls[0]['headers']['X-Joomla-Token']);
        self::assertSame('application/vnd.api+json', $http->calls[0]['headers']['Accept']);
        self::assertSame('application/json', $http->calls[2]['headers']['Content-Type']);
    }

    #[Test]
    public function write_payload_is_flat_json_with_no_data_envelope(): void
    {
        // AssertApiAccess::getRequestData() json_decodes the raw body and
        // treats its top-level keys as the record fields.
        $http = new FakeTransport([
            self::releaseList([]),
            self::releaseList([['id' => 5, 'version' => '1.1.0', 'ordering' => 3]]),
            self::ok(['data' => ['attributes' => ['id' => 1]]]),
        ]);

        self::publisher($http)->upsertRelease(self::release('1.2.0'));

        $sent = json_decode((string) $http->calls[2]['body'], true);

        self::assertSame('1.2.0', $sent['version']);
        self::assertSame(7, $sent['category_id']);
        self::assertArrayNotHasKey('data', $sent);
    }

    #[Test]
    public function unexpected_maturity_is_refused_before_any_request(): void
    {
        // ReleaseTable::check() rewrites anything outside the allowed set to
        // 'beta' without complaint, and Joomla then hides the update from
        // sites that have not opted into pre-release updates.
        $http = new FakeTransport([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/beta/');

        self::publisher($http)->upsertRelease(self::release('1.2.0', ['maturity' => 'production']));
    }

    #[Test]
    public function allowed_maturities_match_what_ars_accepts(): void
    {
        self::assertSame(['alpha', 'beta', 'rc', 'stable'], ArsPublisher::MATURITIES);

        foreach (ArsPublisher::MATURITIES as $maturity) {
            ArsPublisher::assertMaturity($maturity);
        }

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function unrendered_markdown_notes_are_refused(): void
    {
        // Proclaim 10.3.6's download page shipped with literal "##" and "**"
        // because the Markdown was never converted, and the publish reported
        // success throughout.
        $markdown = "## What's Changed\n* fix(api): something\n* **breaking**: else\n";

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/render-notes/');

        self::publisher(new FakeTransport([]))->upsertRelease(self::release('1.2.0', ['notes' => $markdown]));
    }

    #[Test]
    public function html_notes_pass_and_empty_notes_are_allowed(): void
    {
        // Hand-written HTML containing an asterisk or a hyphen list must not
        // trip the heuristic, and a release with no notes is a choice.
        foreach (['<p>Fixed <strong>a * b</strong></p>', '<ul><li>- dash</li></ul>', '', '   '] as $notes) {
            ArsPublisher::assertRenderedNotes($notes);
        }

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function existing_item_is_updated_not_duplicated(): void
    {
        $http = new FakeTransport([
            self::itemList([['id' => 5, 'url' => 'https://github.com/o/r/releases/download/v1.2.0/pkg_x-1.2.0.zip']]),
            self::ok(['data' => ['attributes' => ['id' => 5]]]),
        ]);

        $result = self::publisher($http)->upsertItem(self::item());

        self::assertSame(['id' => 5, 'created' => false], $result);
        self::assertSame('PATCH', $http->calls[1]['method']);
    }

    #[Test]
    public function environments_are_sent_as_an_object_so_modsecurity_does_not_block_them(): void
    {
        // As a JSON list, ModSecurity's CRS flattens the field into argument
        // names `environments.environments`, and rule 930120 blocks `.env`
        // there. Keyed "0","1" the names carry no `.env`, and PHP decodes the
        // sequential keys back to the same list.
        $http = new FakeTransport([
            self::itemList([]),
            self::ok(['data' => ['attributes' => ['id' => 9]]]),
        ]);

        self::publisher($http)->upsertItem(self::item());

        $body = (string) $http->calls[1]['body'];

        self::assertSame('POST', $http->calls[1]['method']);
        self::assertStringContainsString('"environments":{"0":1,"1":2}', $body);
        self::assertSame([1, 2], json_decode($body, true)['environments']);
    }

    #[Test]
    public function environments_are_sent_as_an_object_on_update_too(): void
    {
        $http = new FakeTransport([
            self::itemList([['id' => 5, 'url' => 'https://github.com/o/r/releases/download/v1.2.0/pkg_x-1.2.0.zip']]),
            self::ok(['data' => ['attributes' => ['id' => 5]]]),
        ]);

        self::publisher($http)->upsertItem(self::item());

        self::assertSame('PATCH', $http->calls[1]['method']);
        self::assertStringContainsString('"environments":{"0":1,"1":2}', (string) $http->calls[1]['body']);
    }

    #[Test]
    public function a_hosted_file_item_is_posted_with_its_filename_and_no_url(): void
    {
        $http = new FakeTransport([
            self::itemList([]),
            self::ok(['data' => ['attributes' => ['id' => 12]]]),
        ]);

        self::publisher($http)->upsertItem(self::fileItem());

        $sent = json_decode((string) $http->calls[1]['body'], true);

        self::assertSame('POST', $http->calls[1]['method']);
        self::assertSame('file', $sent['type']);
        self::assertSame('pkg_x-1.2.0.zip', $sent['filename']);
        self::assertSame('', $sent['url']);
    }

    #[Test]
    public function switching_a_link_item_to_a_hosted_file_updates_it_in_place(): void
    {
        // The same zip, previously a GitHub link: moving it into the ARS
        // repository must PATCH that item, not add a second download.
        $http = new FakeTransport([
            self::itemList([['id' => 5, 'url' => 'https://github.com/o/r/releases/download/v1.2.0/pkg_x-1.2.0.zip']]),
            self::ok(['data' => ['attributes' => ['id' => 5]]]),
        ]);

        $result = self::publisher($http)->upsertItem(self::fileItem());

        self::assertSame(['id' => 5, 'created' => false], $result);
        self::assertSame('PATCH', $http->calls[1]['method']);
    }

    #[Test]
    public function an_existing_hosted_file_item_is_matched_by_filename(): void
    {
        $http = new FakeTransport([
            self::itemList([['id' => 8, 'url' => '', 'filename' => 'pkg_x-1.2.0.zip']]),
            self::ok(['data' => ['attributes' => ['id' => 8]]]),
        ]);

        self::assertSame(['id' => 8, 'created' => false], self::publisher($http)->upsertItem(self::fileItem()));
    }

    #[Test]
    public function a_file_item_needs_a_bare_filename(): void
    {
        // A path would point ARS outside the category's repository directory.
        $this->expectException(\InvalidArgumentException::class);

        self::publisher(new FakeTransport([]))->upsertItem(['filename' => '../pkg_x-1.2.0.zip'] + self::fileItem());
    }

    #[Test]
    public function item_match_is_on_the_whole_basename(): void
    {
        // A suffix match would claim other-pkg_x-1.2.0.zip when looking for
        // pkg_x-1.2.0.zip, and PATCH the wrong download item.
        $http = new FakeTransport([
            self::itemList([['id' => 5, 'url' => 'https://github.com/o/r/releases/download/v1/other-pkg_x-1.2.0.zip']]),
            self::ok(['data' => ['attributes' => ['id' => 9]]]),
        ]);

        $result = self::publisher($http)->upsertItem(self::item());

        self::assertSame(['id' => 9, 'created' => true], $result);
    }

    #[Test]
    public function item_without_a_url_is_skipped_not_a_crash(): void
    {
        // ARS items of type "file" carry a filename instead of a url.
        $http = new FakeTransport([
            self::ok(['data' => [['type' => 'items', 'id' => '10', 'attributes' => ['id' => 10]]]]),
            self::ok(['data' => ['attributes' => ['id' => 11]]]),
        ]);

        self::assertSame(11, self::publisher($http)->upsertItem(self::item())['id']);
    }

    #[Test]
    public function item_match_ignores_a_query_string(): void
    {
        $http = new FakeTransport([
            self::itemList([['id' => 5, 'url' => 'https://cdn.example/pkg_x-1.2.0.zip?token=abc']]),
            self::ok(['data' => ['attributes' => ['id' => 5]]]),
        ]);

        self::assertSame(5, self::publisher($http)->upsertItem(self::item())['id']);
    }

    #[Test]
    public function item_without_environments_is_refused_before_any_request(): void
    {
        // #58: an item with no environments makes ARS emit update XML with
        // php_minimum 8.5 and a Joomla 6.1+/7-only targetplatform.
        $http = new FakeTransport([]);
        $item = self::item();
        unset($item['environments']);

        $this->expectException(\InvalidArgumentException::class);

        self::publisher($http)->upsertItem($item);
    }

    #[Test]
    public function environments_validation_matches_the_shell_contract(): void
    {
        foreach ([[1], ['1'], [1, '2', 3]] as $ok) {
            ArsPublisher::assertEnvironments($ok);
        }

        foreach ([null, [], 'null', ['abc'], [1.5], [null], 17] as $bad) {
            try {
                ArsPublisher::assertEnvironments($bad);
                self::fail('accepted invalid environments: ' . var_export($bad, true));
            } catch (\InvalidArgumentException) {
                // expected
            }
        }

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function changelog_url_validation_accepts_only_what_joomla_can_fetch(): void
    {
        foreach (['', 'https://raw.githubusercontent.com/o/r/main/build/x-changelog.xml', 'http://example.com/c.xml'] as $ok) {
            ArsPublisher::assertChangelogUrl($ok);
        }

        foreach (['build/x-changelog.xml', '//example.com/c.xml', 'ftp://example.com/c.xml', 'javascript:alert(1)', 'not a url'] as $bad) {
            try {
                ArsPublisher::assertChangelogUrl($bad);
                self::fail('accepted an unusable changelog URL: ' . $bad);
            } catch (\InvalidArgumentException) {
                // expected
            }
        }

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function a_changelog_url_goes_out_on_create_and_on_update(): void
    {
        // A PATCH that leaves a field out gets the form default, so a
        // re-publish without it would put the HTML download page back as the
        // changelog Joomla's Update screen reads.
        $url = 'https://raw.githubusercontent.com/o/r/main/build/x-changelog.xml';

        $create = new FakeTransport([
            self::releaseList([]),
            self::ok(['data' => ['attributes' => ['id' => 77]]]),
        ]);
        self::publisher($create)->upsertRelease(self::release('1.2.0', ['ordering' => 42, 'changelog_url' => $url]));

        self::assertSame('POST', $create->calls[1]['method']);
        self::assertSame($url, json_decode((string) $create->calls[1]['body'], true)['changelog_url']);

        $update = new FakeTransport([
            self::releaseList([['id' => 42, 'version' => '1.2.0', 'ordering' => 12]]),
            self::ok(['data' => ['attributes' => ['id' => 42]]]),
        ]);
        self::publisher($update)->upsertRelease(self::release('1.2.0', ['changelog_url' => $url]));

        self::assertSame('PATCH', $update->calls[1]['method']);
        self::assertSame($url, json_decode((string) $update->calls[1]['body'], true)['changelog_url']);
    }

    #[Test]
    public function publish_threads_the_release_id_into_the_item(): void
    {
        $http = new FakeTransport([
            self::releaseList([]),
            self::releaseList([['id' => 5, 'version' => '1.1.0', 'ordering' => 3]]),
            self::ok(['data' => ['attributes' => ['id' => 88]]]),
            self::itemList([]),
            self::ok(['data' => ['attributes' => ['id' => 99]]]),
        ]);

        $item = self::item();
        unset($item['release_id']);

        $result = self::publisher($http)->publish(self::release('1.2.0'), $item);

        self::assertSame(
            ['releaseId' => 88, 'itemId' => 99, 'releaseCreated' => true, 'itemCreated' => true],
            $result
        );
        self::assertStringContainsString('release_id=88', $http->calls[3]['url']);
        self::assertSame(88, json_decode((string) $http->calls[4]['body'], true)['release_id']);
    }

    #[Test]
    public function a_create_that_returns_no_id_is_an_error(): void
    {
        $http = new FakeTransport([
            self::releaseList([]),
            self::releaseList([['id' => 5, 'version' => '1.1.0', 'ordering' => 3]]),
            self::ok(['data' => ['attributes' => []]]),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/returned no id/');

        self::publisher($http)->upsertRelease(self::release('1.2.0'));
    }

    // --- helpers ---------------------------------------------------------

    private static function publisher(HttpTransport $http, ?string $timezone = null): ArsPublisher
    {
        return new ArsPublisher(self::ENDPOINT, 'secret-token', $http, ArsPublisher::userTimezone($timezone));
    }

    /**
     * A category's attributes, as the API returns them, published and supported.
     *
     * @param  array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function category(array $overrides = []): array
    {
        return $overrides + [
            'id'           => 7,
            'title'        => 'Example',
            'published'    => '1',
            'is_supported' => '1',
        ];
    }

    /**
     * An update stream's attributes, as the API returns them, for pkg_example.
     *
     * @param  array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function stream(array $overrides = []): array
    {
        return $overrides + [
            'id'        => 6,
            'element'   => 'pkg_example',
            'type'      => 'packages',
            'client_id' => '0',
            'folder'    => '',
            'published' => '1',
        ];
    }

    /**
     * An ARS whose token user is on Chicago time, holding release 1.2.0.
     */
    private static function chicagoArs(): FakeArs
    {
        return new FakeArs(new \DateTimeZone('America/Chicago'), [
            ['id' => 42, 'category_id' => 7, 'version' => '1.2.0', 'ordering' => 9, 'created' => '2026-12-04 06:12:09'],
        ]);
    }

    /**
     * @param  array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function release(string $version, array $overrides = []): array
    {
        return $overrides + [
            'category_id' => 7,
            'version'     => $version,
            'alias'       => 'x-' . str_replace('.', '-', $version),
            'maturity'    => 'stable',
            'notes'       => '<p>notes</p>',
            'published'   => 1,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function fileItem(): array
    {
        return ['type' => 'file', 'filename' => 'pkg_x-1.2.0.zip', 'url' => ''] + self::item();
    }

    private static function item(): array
    {
        return [
            'release_id'   => 42,
            'title'        => 'pkg_x-1.2.0',
            'type'         => 'link',
            'url'          => 'https://github.com/o/r/releases/download/v1.2.0/pkg_x-1.2.0.zip',
            'environments' => [1, 2],
            'published'    => 1,
        ];
    }

    /**
     * @param list<array{id: int, version: string}> $releases
     */
    private static function releaseList(array $releases): HttpResponse
    {
        return self::ok(['data' => array_map(
            static fn (array $r): array => ['type' => 'releases', 'id' => (string) $r['id'], 'attributes' => $r],
            $releases
        )]);
    }

    /**
     * @param list<array{id: int, url: string}> $items
     */
    private static function itemList(array $items): HttpResponse
    {
        return self::ok(['data' => array_map(
            static fn (array $i): array => ['type' => 'items', 'id' => (string) $i['id'], 'attributes' => $i],
            $items
        )]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function ok(array $payload): HttpResponse
    {
        return new HttpResponse(200, json_encode($payload, \JSON_THROW_ON_ERROR));
    }
}

/**
 * Replays canned responses in order and records what was sent.
 *
 * Running out of responses is a failure rather than a null: it means the
 * publisher made a request the test did not anticipate, which for this class
 * is the interesting kind of bug.
 */
final class FakeTransport implements HttpTransport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string|null}> */
    public array $calls = [];

    /** @param list<HttpResponse> $responses */
    public function __construct(private array $responses = [])
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

        $response = array_shift($this->responses);

        if ($response === null) {
            throw new \RuntimeException("Unexpected {$method} {$url} — no canned response left.");
        }

        return $response;
    }
}

/**
 * A stateful stand-in for the ARS releases API.
 *
 * It stores what it is sent the way ARS does: `created` and `modified` are read
 * in the token user's time zone and kept in UTC, the effect of release.xml's
 * `filter="user_utc"`, and a new release's `created` becomes the current time.
 * That reproduces the reported drift. Whether ARS itself still behaves so is
 * for a live read-back to show, not this.
 */
final class FakeArs implements HttpTransport
{
    /** @var array<int, array<string, mixed>> Releases by id, their dates in UTC. */
    public array $releases = [];

    /** @param list<array<string, mixed>> $releases */
    public function __construct(private readonly \DateTimeZone $userTimezone, array $releases = [])
    {
        foreach ($releases as $release) {
            $this->releases[(int) $release['id']] = $release;
        }
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $path = (string) parse_url($url, \PHP_URL_PATH);

        if ($method === 'GET' && str_ends_with($path, '/releases')) {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $category = (int) ($query['category_id'] ?? 0);

            return self::json(['data' => array_values(array_map(
                static fn (array $release): array => ['type' => 'releases', 'id' => (string) $release['id'], 'attributes' => $release],
                array_filter($this->releases, static fn (array $release): bool => (int) $release['category_id'] === $category)
            ))]);
        }

        $record = json_decode((string) $body, true, 512, \JSON_THROW_ON_ERROR);

        if ($method === 'PATCH' && preg_match('#/releases/(\d+)$#', $path, $match) === 1) {
            $id = (int) $match[1];

            $this->releases[$id] = $this->stored($record) + $this->releases[$id];

            return self::json(['data' => ['attributes' => ['id' => $id]]]);
        }

        if ($method === 'POST' && str_ends_with($path, '/releases')) {
            $id = max([0, ...array_keys($this->releases)]) + 1;

            $this->releases[$id] = ['id' => $id, 'created' => gmdate('Y-m-d H:i:s')] + $this->stored($record);

            return self::json(['data' => ['attributes' => ['id' => $id]]]);
        }

        throw new \RuntimeException("FakeArs has no route for {$method} {$url}.");
    }

    /**
     * @param  array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    private function stored(array $record): array
    {
        foreach (['created', 'modified'] as $field) {
            $value = $record[$field] ?? null;

            if (\is_string($value) && $value !== '' && $value !== '0000-00-00 00:00:00') {
                $record[$field] = (new \DateTimeImmutable($value, $this->userTimezone))
                    ->setTimezone(new \DateTimeZone('UTC'))
                    ->format('Y-m-d H:i:s');
            }
        }

        return $record;
    }

    /** @param array<string, mixed> $payload */
    private static function json(array $payload): HttpResponse
    {
        return new HttpResponse(200, json_encode($payload, \JSON_THROW_ON_ERROR));
    }
}
