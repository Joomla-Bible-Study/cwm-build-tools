<?php

declare(strict_types=1);

namespace CWM\BuildTools\Tests\Dev;

use CWM\BuildTools\Dev\JoomlaCli;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * JoomlaCli only builds commands, so it is tested by the argv it returns. A
 * site with `.ddev/config.yaml` at its root runs Joomla's CLI through
 * `ddev exec`; any other site runs it with PHP on this machine.
 */
final class JoomlaCliTest extends TestCase
{
    private string $site;

    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir() . '/cwm-joomla-cli-' . bin2hex(random_bytes(6));
        mkdir($this->site . '/cli', 0o777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->site . '/.ddev/config.yaml');
        @rmdir($this->site . '/.ddev');
        @rmdir($this->site . '/cli');
        @rmdir($this->site);
    }

    #[Test]
    public function a_site_on_this_machine_runs_the_cli_with_php_and_no_shell(): void
    {
        $cli = new JoomlaCli($this->site, '/usr/bin/php');

        self::assertFalse($cli->inContainer());
        self::assertSame(
            ['/usr/bin/php', $this->site . '/cli/joomla.php', 'extension:remove', '42', '--no-interaction'],
            $cli->command(['extension:remove', '42', '--no-interaction'])
        );
    }

    #[Test]
    public function a_ddev_site_runs_the_cli_through_ddev_exec_with_its_arguments_escaped(): void
    {
        $this->makeDdevSite();
        $cli = new JoomlaCli($this->site, '/usr/bin/php');

        self::assertTrue($cli->inContainer());
        self::assertSame(
            ['ddev', 'exec', "'php' 'cli/joomla.php' 'extension:install' '--path=/var/www/html/tmp/a b.zip'"],
            $cli->command(['extension:install', '--path=/var/www/html/tmp/a b.zip'])
        );
    }

    #[Test]
    public function an_argument_with_a_quote_stays_one_argument_in_the_container_shell(): void
    {
        $this->makeDdevSite();

        $line = (new JoomlaCli($this->site))->command(["it's; rm -rf /"])[2];

        self::assertSame("'php' 'cli/joomla.php' 'it'\\''s; rm -rf /'", $line);
    }

    #[Test]
    public function a_container_command_is_escaped_the_same_way(): void
    {
        $this->makeDdevSite();

        self::assertSame(
            ['ddev', 'exec', "'test' '-f' '/var/www/html/tmp/x.zip'"],
            (new JoomlaCli($this->site))->containerCommand(['test', '-f', '/var/www/html/tmp/x.zip'])
        );
    }

    #[Test]
    public function a_path_on_this_machine_is_passed_unchanged(): void
    {
        self::assertSame('/anywhere/x.zip', (new JoomlaCli($this->site))->pathFor('/anywhere/x.zip'));
    }

    #[Test]
    public function a_ddev_site_maps_paths_inside_it_and_none_outside_it(): void
    {
        $this->makeDdevSite();
        $cli = new JoomlaCli($this->site);

        self::assertSame('/var/www/html/tmp/x.zip', $cli->pathFor($this->site . '/tmp/x.zip'));
        self::assertSame('/var/www/html', $cli->pathFor($this->site));
        self::assertNull($cli->pathFor('/elsewhere/x.zip'));
        // A sibling whose name starts with the site's is not inside it.
        self::assertNull($cli->pathFor($this->site . '-other/x.zip'));
    }

    /**
     * Marks the test site as a DDEV project.
     */
    private function makeDdevSite(): void
    {
        mkdir($this->site . '/.ddev', 0o777, true);
        file_put_contents($this->site . '/.ddev/config.yaml', "name: test\n");
    }
}
