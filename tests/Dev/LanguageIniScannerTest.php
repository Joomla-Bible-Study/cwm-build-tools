<?php

declare(strict_types=1);

namespace CWM\BuildTools\Tests\Dev;

use CWM\BuildTools\Dev\LanguageIniScanner;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Each check fires on the line Joomla would get wrong, and nowhere else.
 *
 * The clean cases matter as much as the broken ones. A lint that flags a
 * valid file gets switched off, and the first prototype did exactly that: it
 * split lines on PCRE's `\R`, which also matches byte 0x85 inside CJK text,
 * and reported hundreds of errors in files Joomla reads fine.
 */
final class LanguageIniScannerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/cwm-language-lint-tests-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tmpDir);
    }

    #[Test]
    public function a_clean_file_has_no_findings(): void
    {
        $findings = $this->checkContents(implode("\n", [
            '; A comment',
            '[A_SECTION]',
            '',
            'COM_X_TITLE="Title"',
            'COM_X_SPACED = "Spaced"',
            'COM_X_NOTE="Value" ; a note after the value',
            'COM_X_ESCAPED="Say \"hi\" now"',
            'COM_X_ONE_ESCAPED="A 5\" screen"',
            'COM_X_PLACEHOLDERS="%1$s of %2$d, 100%%"',
            'COM_X_EMPTY=""',
            'COM_X.DOTTED-KEY:PART*="Odd but valid key characters"',
        ]) . "\n");

        self::assertSame([], $findings);
    }

    #[Test]
    public function cjk_text_with_byte_0x85_and_crlf_endings_is_clean(): void
    {
        // 雅 is E9 9B 85 in UTF-8. Splitting on \R without the u flag cut it in two.
        $findings = $this->checkContents("JBS_BBK_SONG_OF_SOLOMON=\"雅歌\"\r\nJBS_BBK_ZEPHANIAH=\"西番雅书\"\r\nCOM_X_ZH=\"阅读\"\r\n");

        self::assertSame([], $findings);
    }

    #[Test]
    public function a_byte_order_mark_is_fine(): void
    {
        self::assertSame([], $this->checkContents("\xEF\xBB\xBFCOM_X_FIRST=\"One\"\nCOM_X_SECOND=\"Two\"\n"));
    }

    #[Test]
    public function reports_qq_which_shows_as_typed(): void
    {
        $findings = $this->checkContents("COM_X_OK=\"Fine\"\nCOM_X_QQ=\"the \"_QQ_\"more\"_QQ_\" button\"\n");

        self::assertSame([[2, 'qq']], $this->lineChecks($findings));
    }

    #[Test]
    public function reports_an_odd_number_of_quotes(): void
    {
        $findings = $this->checkContents("COM_X_DE=\"Die Komponente „LivingWord\" an.\"\nCOM_X_OK=\"Fine\"\n");

        self::assertSame([[1, 'quotes']], $this->lineChecks($findings));
    }

    #[Test]
    public function an_unclosed_quote_is_reported_at_its_line(): void
    {
        $findings = $this->checkContents("COM_X_A=\"a\"\nCOM_X_B=\"open\nCOM_X_C=\"c\"\n");

        self::assertSame([[2, 'quotes']], $this->lineChecks($findings));
    }

    #[Test]
    public function reports_lines_that_are_not_key_equals_quoted_value(): void
    {
        $findings = $this->checkContents(implode("\n", [
            'com_x_lower="Lower-case key"',
            'COM_X_BARE=No quotes',
            'a fragment of a value broken across lines',
            'COM_X_TRAILING="Value" text after it',
        ]) . "\n");

        self::assertSame([[1, 'format'], [2, 'format'], [3, 'format'], [4, 'format']], $this->lineChecks($findings));
    }

    #[Test]
    public function a_reserved_key_drops_the_whole_file(): void
    {
        $findings = $this->checkContents("COM_X_A=\"a\"\nYES=\"y\"\nCOM_X_B=\"b\"\n");

        self::assertSame([[2, 'file'], [2, 'reserved']], $this->lineChecks($findings));
        self::assertStringContainsString('none of its strings load', $findings[0]['message']);
        self::assertSame('YES="y"', $findings[0]['snippet']);
    }

    #[Test]
    public function reports_two_quotes_in_a_row_inside_a_value(): void
    {
        $findings = $this->checkContents("COM_X_LINK=\"<a href=\"\"%s\"\">Read more</a>\"\nCOM_X_ESCAPED=\"<a href=\\\"%s\\\">Read more</a>\"\n");

        self::assertSame([[1, 'doubled']], $this->lineChecks($findings));
    }

    #[Test]
    public function reports_two_entries_on_one_line(): void
    {
        // The first: an even quote count, which passes Joomla's own debug check.
        // The second: a stray quote at the end as well, reported as the merge
        // rather than as an odd count, since the merge is what to fix.
        $findings = $this->checkContents(implode("\n", [
            'PLG_X_XML_DESCRIPTION = "Offers task routines"PLG_X_ANALYTICS_TITLE="Analytics Rollup"',
            'PLG_X_OTHER="Nabízí rutiny"PLG_X_ANALYTICS_TITLE="Souhrn""',
            'PLG_X_FINE="Set KEY=value pairs in the \\"Options\\" tab"',
        ]) . "\n");

        self::assertSame([[1, 'merged'], [2, 'merged']], $this->lineChecks($findings));
        self::assertStringStartsWith('PLG_X_ANALYTICS_TITLE starts inside this value', $findings[0]['message']);
    }

    #[Test]
    public function reports_a_key_set_twice_at_its_second_line(): void
    {
        $findings = $this->checkContents("COM_X_A=\"First\"\nCOM_X_B=\"b\"\n[OTHER]\nCOM_X_A=\"Second\"\n");

        self::assertSame([[4, 'duplicate']], $this->lineChecks($findings));
        self::assertStringContainsString('already set on line 1', $findings[0]['message']);
    }

    #[Test]
    public function reports_bytes_that_are_not_utf8_once(): void
    {
        $findings = $this->checkContents("COM_X_A=\"a\"\nCOM_X_LATIN1=\"\xE9t\xE9\"\nCOM_X_MORE=\"\xFF\"\n");

        self::assertSame([[2, 'encoding']], $this->lineChecks($findings));
    }

    #[Test]
    public function an_unreadable_file_is_a_finding(): void
    {
        self::assertSame([[0, 'read']], $this->lineChecks((new LanguageIniScanner())->check($this->tmpDir . '/missing.ini')));
    }

    #[Test]
    public function finds_only_ini_files_inside_language_folders(): void
    {
        $this->write('admin/language/en-GB/com_x.ini', "COM_X=\"x\"\n");
        $this->write('admin/language/en-GB/com_x.sys.ini', "COM_X=\"x\"\n");
        $this->write('modules/mod_x/language/de-DE/mod_x.ini', "MOD_X=\"x\"\n");
        $this->write('build/language/en-GB/pkg_x.sys.ini', "PKG_X=\"x\"\n");
        $this->write('admin/config/settings.ini', "NOT_A_LANGUAGE_FILE=\"x\"\n");
        $this->write('admin/language/en-GB/readme.txt', "Not an ini file\n");

        self::assertSame([
            'admin/language/en-GB/com_x.ini',
            'admin/language/en-GB/com_x.sys.ini',
            'build/language/en-GB/pkg_x.sys.ini',
            'modules/mod_x/language/de-DE/mod_x.ini',
        ], (new LanguageIniScanner())->files($this->tmpDir, ['.']));
    }

    #[Test]
    public function skips_the_default_folders_and_the_configured_ones(): void
    {
        $this->write('admin/language/en-GB/com_x.ini', "COM_X=\"x\"\n");

        foreach (['vendor', 'node_modules', '.git', 'tests', 'libraries', 'build/dist', 'plugins/content/submodule', 'admin/src/Addon/vendored'] as $folder) {
            $this->write($folder . '/language/en-GB/broken.ini', "broken line\n");
        }

        $files = (new LanguageIniScanner())->files(
            $this->tmpDir,
            ['.'],
            [...LanguageIniScanner::DEFAULT_SKIP, '/admin/src/Addon/vendored/'],
            ['submodule']
        );

        self::assertSame(['admin/language/en-GB/com_x.ini'], $files);
    }

    #[Test]
    public function skips_match_inside_the_project_not_above_it(): void
    {
        // A CI checkout under a folder named build/ or tests/ is still checked.
        $project = $this->tmpDir . '/build/tests/project';
        mkdir($project . '/site/language/en-GB', 0o777, true);
        file_put_contents($project . '/site/language/en-GB/com_x.ini', "COM_X=\"x\"\n");

        self::assertSame(['site/language/en-GB/com_x.ini'], (new LanguageIniScanner())->files($project, ['.']));
    }

    #[Test]
    public function scan_reports_findings_by_project_relative_file(): void
    {
        $this->write('admin/language/en-GB/com_x.ini', "COM_X=\"x\"\nCOM_X=\"again\"\n");
        $this->write('site/language/en-GB/com_x.ini', "COM_Y=\"y\"\n");

        $result = (new LanguageIniScanner())->scan($this->tmpDir, ['admin', 'site/']);

        self::assertSame(['admin/language/en-GB/com_x.ini', 'site/language/en-GB/com_x.ini'], $result['files']);
        self::assertSame(
            [['file' => 'admin/language/en-GB/com_x.ini', 'line' => 2, 'check' => 'duplicate']],
            array_map(static fn (array $f): array => ['file' => $f['file'], 'line' => $f['line'], 'check' => $f['check']], $result['findings'])
        );
    }

    /**
     * Check a language file with the given contents.
     *
     * @return list<array{line: int, check: string, message: string, snippet: string}>
     */
    private function checkContents(string $contents): array
    {
        $path = $this->tmpDir . '/language/en-GB/com_x.ini';
        @mkdir(\dirname($path), 0o777, true);
        file_put_contents($path, $contents);

        return (new LanguageIniScanner())->check($path);
    }

    /**
     * The line and check of each finding, in order.
     *
     * @param  list<array{line: int, check: string}>  $findings
     *
     * @return list<array{0: int, 1: string}>
     */
    private function lineChecks(array $findings): array
    {
        return array_map(static fn (array $f): array => [$f['line'], $f['check']], $findings);
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->tmpDir . '/' . $relative;

        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0o777, true);
        }

        file_put_contents($path, $contents);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;

            if (is_link($path) || !is_dir($path)) {
                unlink($path);

                continue;
            }

            $this->rrmdir($path);
        }

        rmdir($dir);
    }
}
