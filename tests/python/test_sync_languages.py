"""
Tests for the placeholder/markup protection in scripts/sync-languages.py.

Every corruption asserted here was produced by a real translation run against
Proclaim's action-log strings, and shipped as valid INI that failed silently at
runtime. Joomla substitutes {placeholder} tokens when it renders each log row,
so a renamed token never matches and the literal text reaches the user.

Stdlib unittest, no dependencies:

    python3 -m unittest discover -s tests/python -v
"""

import importlib.util
import json
import os
import unittest

# The script is not an importable module (hyphenated, and it runs work at
# import time only under __main__), so load it by path.
_SCRIPT = os.path.join(
    os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))),
    'scripts', 'sync-languages.py'
)
_spec = importlib.util.spec_from_file_location('sync_languages', _SCRIPT)
sync = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(sync)


# The en-GB source that was corrupted in the wild.
ACTION_LOG = (
    "User <a href='{accountlink}'>{username}</a> updated {type} "
    "<a href='{itemlink}'>{title}</a> ({origin})"
)


class MaskProtectedTest(unittest.TestCase):
    def test_placeholders_are_replaced_by_sentinels(self):
        masked, tokens = sync.mask_protected('Hello {username}')

        self.assertNotIn('{username}', masked)
        self.assertIn('{username}', tokens)

    def test_html_tags_are_protected(self):
        masked, tokens = sync.mask_protected("<a href='{link}'>x</a>")

        self.assertNotIn('<a', masked)
        self.assertNotIn('</a>', masked)
        self.assertIn('</a>', tokens)

    def test_printf_specifiers_are_protected(self):
        _, tokens = sync.mask_protected('Copied %1$s files in %s seconds')

        self.assertIn('%1$s', tokens)
        self.assertIn('%s', tokens)

    def test_every_specifier_style_in_the_real_files_is_protected(self):
        """
        A survey of Proclaim's en-GB files turned up %s, %d, %1$d..%4$d, %2$s,
        %t and %%. An earlier pattern covered only %s and %d, which would have
        left "Migrating %d of %t files..." half-protected.
        """
        source = 'Migrating %d of %t files, %1$d done, %2$s left, 100%% sure'
        masked, tokens = sync.mask_protected(source)

        for spec in ('%d', '%t', '%1$d', '%2$s', '%%'):
            self.assertIn(spec, tokens, f'{spec} must be protected')

        self.assertEqual(source, sync.unmask_protected(masked, tokens))

    def test_real_migrating_string_round_trips(self):
        source = 'Migrating %d of %t files...'
        masked, tokens = sync.mask_protected(source)

        self.assertEqual(source, sync.unmask_protected(masked, tokens))

    def test_translatable_words_survive_masking(self):
        masked, _ = sync.mask_protected(ACTION_LOG)

        for word in ('User', 'updated'):
            self.assertIn(word, masked)

    def test_round_trip_is_lossless(self):
        masked, tokens = sync.mask_protected(ACTION_LOG)

        self.assertEqual(ACTION_LOG, sync.unmask_protected(masked, tokens))

    def test_round_trip_with_ten_or_more_tokens(self):
        """ZQX1ZQX must not be mistaken for part of ZQX10ZQX."""
        text = ' '.join('{p%d}' % i for i in range(12))
        masked, tokens = sync.mask_protected(text)

        self.assertEqual(text, sync.unmask_protected(masked, tokens))

    def test_sentinel_recovered_despite_case_change(self):
        masked, tokens = sync.mask_protected('Hello {username}')

        self.assertIn('{username}', sync.unmask_protected(masked.lower(), tokens))

    def test_sentinel_recovered_despite_injected_spaces(self):
        masked, tokens = sync.mask_protected('Hello {username}')
        mangled = masked.replace('ZQX', 'Z Q X')

        self.assertIn('{username}', sync.unmask_protected(mangled, tokens))


class TranslationIsSafeTest(unittest.TestCase):
    def test_faithful_translation_is_accepted(self):
        translated = (
            "Benutzer <a href='{accountlink}'>{username}</a> aktualisierte {type} "
            "<a href='{itemlink}'>{title}</a> ({origin})"
        )

        self.assertTrue(sync.translation_is_safe(ACTION_LOG, translated))

    def test_reordered_placeholders_are_accepted(self):
        """Word order differs per language; only the set must match."""
        translated = (
            "<a href='{accountlink}'>{username}</a> felhasznalo frissitette {type} "
            "<a href='{itemlink}'>{title}</a> ({origin})"
        )

        self.assertTrue(sync.translation_is_safe(ACTION_LOG, translated))

    def test_translated_placeholder_name_is_rejected(self):
        """The nl-NL failure: {username} -> {gebruikersnaam}, never substitutes."""
        translated = (
            "Gebruiker <a href='{accountlink}'>{gebruikersnaam}</a> heeft {type} "
            "<a href='{itemlink}'>{titel}</a> bijgewerkt ({origin})"
        )

        self.assertFalse(sync.translation_is_safe(ACTION_LOG, translated))

    def test_eaten_closing_brace_is_rejected(self):
        """The hu-HU failure: {username</a> is an unmatchable token."""
        translated = (
            "<a href='{accountlink}'>{username</a> felhasznalo frissitette {type} "
            "<a href='{itemlink}'>{title</a> ({origin})"
        )

        self.assertFalse(sync.translation_is_safe(ACTION_LOG, translated))

    def test_unbalanced_anchor_is_rejected(self):
        """The cs-CZ failure: <a> used as a closer, leaving tags open."""
        translated = (
            "Uzivatel <a href='{accountlink}'>{username}<a> aktualizoval {type} "
            "<a href='{itemlink}'>{title}<a> ({origin})"
        )

        self.assertFalse(sync.translation_is_safe(ACTION_LOG, translated))

    def test_closing_tag_reduced_to_angle_bracket_is_rejected(self):
        """Also seen in nl-NL: </a> collapsed to >."""
        translated = (
            "Gebruiker <a href='{accountlink}'>{username}> heeft {type} "
            "<a href='{itemlink}'>{title}> bijgewerkt ({origin})"
        )

        self.assertFalse(sync.translation_is_safe(ACTION_LOG, translated))

    def test_dropped_placeholder_is_rejected(self):
        self.assertFalse(sync.translation_is_safe('Hello {username}', 'Hallo'))

    def test_duplicated_placeholder_is_rejected(self):
        self.assertFalse(
            sync.translation_is_safe('Hello {username}', 'Hallo {username} {username}')
        )

    def test_changed_printf_specifier_is_rejected(self):
        self.assertFalse(sync.translation_is_safe('Copied %1$s files', 'Kopierte %2$s Dateien'))

    def test_dropped_custom_token_is_rejected(self):
        """%t is filled in by the component, and breaks the same way if lost."""
        self.assertFalse(
            sync.translation_is_safe('Migrating %d of %t files...', 'Migration von %d Dateien...')
        )

    def test_reordered_specifiers_are_accepted(self):
        self.assertTrue(
            sync.translation_is_safe('Copied %1$s of %2$s', 'Von %2$s wurden %1$s kopiert')
        )

    def test_empty_translation_is_rejected(self):
        self.assertFalse(sync.translation_is_safe('Hello {username}', ''))
        self.assertFalse(sync.translation_is_safe('Hello {username}', None))
        self.assertFalse(sync.translation_is_safe('Save', '   '))

    def test_empty_source_may_stay_empty(self):
        """
        Language files legitimately contain KEY="". Rejecting those would have
        logged a spurious failure for every one — found by round-tripping all
        4145 real en-GB strings, where this was the only reported problem.
        """
        self.assertTrue(sync.translation_is_safe('', ''))
        self.assertTrue(sync.translation_is_safe('  ', ''))

    def test_plain_string_with_no_protected_parts_is_accepted(self):
        self.assertTrue(sync.translation_is_safe('Save', 'Speichern'))


class RealWorldRegressionTest(unittest.TestCase):
    """
    Each of these shipped. The mask/unmask cycle must reproduce the source
    exactly, so that a well-behaved engine returns something acceptable and a
    misbehaving one is caught rather than written.
    """

    CASES = [
        ACTION_LOG,
        "User <a href='{accountlink}'>{username}</a> deleted {type} {title} ({origin})",
        "<b><u>Embedded code:</u></b> Paste embed code. Use {mp3remote}-{/mp3remote}.",
        'Plain text with no placeholders at all',
        '{onlyplaceholder}',
    ]

    def test_all_round_trip(self):
        for source in self.CASES:
            with self.subTest(source=source[:40]):
                masked, tokens = sync.mask_protected(source)
                restored = sync.unmask_protected(masked, tokens)

                self.assertEqual(source, restored)
                self.assertTrue(sync.translation_is_safe(source, restored))


class LangCodeMapTest(unittest.TestCase):
    """
    sync_keys() translates a missing key only when the folder's tag is in
    LANG_CODE_MAP. For any other tag it copies the en-GB text in, so a gap
    here fills a translation with English without a word of warning.
    """

    def test_joomla_norwegian_tag_translates_to_norwegian(self):
        """nb-NO is the tag Joomla's Norwegian (Bokmål) pack installs."""
        self.assertEqual('no', sync.LANG_CODE_MAP.get('nb-NO'))

    def test_legacy_norwegian_tag_still_translates(self):
        """Projects still shipping no-NO keep their Norwegian syncing until they move."""
        self.assertEqual('no', sync.LANG_CODE_MAP.get('no-NO'))



class _EchoEngine:
    """
    Stands in for the translation endpoint: answers each request with the
    masked text it was sent, so a translation equals its source once unmasked.
    """

    def __init__(self, fail=False):
        self.fail = fail
        self.calls = 0

    def __call__(self, request, timeout=None):
        import io
        import urllib.parse

        self.calls += 1

        if self.fail:
            raise OSError('engine unavailable')

        sent = urllib.parse.parse_qs(request.data.decode('utf-8'))['q']
        body = json.dumps({'data': {'translations': [{'translatedText': q} for q in sent]}}).encode('utf-8')

        class _Response(io.BytesIO):
            def __enter__(self):
                return self

            def __exit__(self, *args):
                return False

        return _Response(body)


class ProtectedTermsTest(unittest.TestCase):
    """
    Product names are masked like placeholders, and a translation that drops
    one is rejected. Seen in Proclaim: "System - Proclamar", "Aufgaben -
    Verkündet", and the component itself as "CWM-Proklamer".
    """

    def setUp(self):
        sync.set_protected_terms(['Proclaim', 'CWM', 'Scripture Links'])

    def tearDown(self):
        sync.set_protected_terms([])

    def test_a_term_is_masked_like_a_placeholder(self):
        masked, tokens = sync.mask_protected('System - Proclaim {count}')

        self.assertNotIn('Proclaim', masked)
        self.assertEqual(['Proclaim', '{count}'], tokens)

    def test_a_term_inside_another_word_is_not_masked(self):
        masked, tokens = sync.mask_protected('Proclaimed loudly')

        self.assertEqual('Proclaimed loudly', masked)
        self.assertEqual([], tokens)

    def test_a_translation_that_drops_a_term_is_rejected(self):
        self.assertFalse(sync.translation_is_safe('System - Proclaim', 'Sistema - Proclamar'))
        self.assertEqual(['Proclaim'], sync.lost_terms('System - Proclaim', 'Sistema - Proclamar'))

    def test_an_inflected_term_counts_as_present(self):
        """Czech declines the name; a human-declined name must never be flagged."""
        self.assertEqual([], sync.lost_terms('Proclaim settings', 'Nastavení Proclaimu'))
        self.assertTrue(sync.translation_is_safe('Proclaim settings', 'Nastavení Proclaimu'))

    def test_a_term_written_against_cjk_text_counts_as_present(self):
        """Japanese and Chinese put no space before a name; that is still the name."""
        sync.set_protected_terms(['LivingWord'])

        self.assertEqual([], sync.lost_terms('Allow users to view the LivingWord home page.', 'ユーザーがLivingWordのホームページを閲覧できるようにする。'))
        self.assertEqual([], sync.lost_terms('LivingWord Daily Reading', '每日LivingWord读经'))
        self.assertEqual(['LivingWord'], sync.lost_terms('LivingWord Daily Reading', 'リビングワードの日々の読書'))

    def test_a_term_inside_a_latin_word_does_not_count(self):
        """A term glued to a preceding Latin letter is part of another word."""
        self.assertEqual(['Proclaim'], sync.lost_terms('Proclaim settings', 'Nastavení XProclaim'))

    def test_a_two_word_term_is_protected_whole(self):
        masked, tokens = sync.mask_protected('Content - Scripture Links')

        self.assertEqual(['Scripture Links'], tokens)
        self.assertEqual(['Scripture Links'], sync.lost_terms('Content - Scripture Links', 'Obsah - Odkazy'))

    def test_without_terms_nothing_is_masked_or_flagged(self):
        sync.set_protected_terms([])

        self.assertEqual(('System - Proclaim', []), sync.mask_protected('System - Proclaim'))
        self.assertEqual([], sync.lost_terms('System - Proclaim', 'Sistema - Proclamar'))

    def test_terms_load_from_config_or_override(self):
        import tempfile

        with tempfile.TemporaryDirectory() as root:
            with open(os.path.join(root, 'cwm-build.config.json'), 'w', encoding='utf-8') as f:
                json.dump({'languages': {'protectedTerms': ['Proclaim', 'CWM']}}, f)

            self.assertEqual(['Proclaim', 'CWM'], sync.load_protected_terms(root))
            self.assertEqual(['A', 'B C'], sync.load_protected_terms(root, 'A,B C'))

        self.assertEqual([], sync.load_protected_terms('/nonexistent'))


class ReplacementRulesTest(unittest.TestCase):
    """
    Replacement rules run over every translated value on every sync. The
    Spanish 'podcast' -> 'pódcast' rule had renamed "Apple Podcasts" and sent
    admins to register at pódcastindex.org.
    """

    SPANISH = {'Podcast': 'pódcast', 'podcast': 'pódcast'}

    def setUp(self):
        sync.set_protected_terms(['Apple Podcasts', 'Podcast Index', 'podcastindex.org'])

    def tearDown(self):
        sync.set_protected_terms([])

    def test_a_rule_does_not_reach_a_protected_term(self):
        self.assertEqual(
            'Escuche en Apple Podcasts o Podcast Index: un pódcast nuevo',
            sync.apply_replacements('Escuche en Apple Podcasts o Podcast Index: un podcast nuevo', self.SPANISH),
        )

    def test_a_rule_does_not_reach_a_domain_listed_as_a_term(self):
        self.assertEqual(
            'Regístrate en podcastindex.org/login para tu pódcast.',
            sync.apply_replacements('Regístrate en podcastindex.org/login para tu podcast.', self.SPANISH),
        )

    def test_a_rule_does_not_reach_a_placeholder_or_tag(self):
        self.assertEqual(
            '<a href="https://podcast.example/{podcast}">pódcast</a>',
            sync.apply_replacements('<a href="https://podcast.example/{podcast}">podcast</a>', self.SPANISH),
        )

    def test_update_translations_applies_rules_this_way(self):
        import tempfile

        with tempfile.NamedTemporaryFile('w', suffix='.ini', delete=False, encoding='utf-8') as f:
            f.write('A="Apple Podcasts y un podcast"\n')

        try:
            sync.update_translations(f.name, value_replacements=self.SPANISH)

            with open(f.name, encoding='utf-8') as g:
                self.assertEqual('A="Apple Podcasts y un pódcast"\n', g.read())
        finally:
            os.unlink(f.name)


class NormalizeIniValueTest(unittest.TestCase):
    """
    The sync reads a value as Joomla does. Each case is what PHP's
    parse_ini_string() returns in raw mode, the mode Joomla parses with.
    """

    CASES = [
        ('"Permissions"    ; review', 'Permissions'),
        ('"Upload', '"Upload'),
        ('"Go to <a href="%s">Admin</a> now."', 'Go to <a href="%s">Admin</a> now.'),
        ('"a "b" c" ; note', 'a "b" c'),
        ('"x" ; y "z"', 'x" ; y "z'),
        ('plain value ; c', 'plain value'),
        ('""', ''),
        ('"semi;colon inside"', 'semi;colon inside'),
        ('"tab"\t; c', 'tab'),
        ('"Hello"\n', 'Hello'),
    ]

    def test_values_read_as_php_raw_mode_reads_them(self):
        for raw, expected in self.CASES:
            with self.subTest(raw=raw):
                self.assertEqual(expected, sync.normalize_ini_value(raw))

    def test_a_comment_is_not_part_of_the_value(self):
        import tempfile

        with tempfile.NamedTemporaryFile('w', suffix='.ini', delete=False, encoding='utf-8') as f:
            f.write('JGLOBAL_PERMISSIONS_ANCHOR = "Set Permissions"    ; review\n')

        try:
            _, values, _ = sync.parse_ini_file(f.name)
            self.assertEqual({'JGLOBAL_PERMISSIONS_ANCHOR': 'Set Permissions'}, values)
        finally:
            os.unlink(f.name)


class GlobalReplacementsTest(unittest.TestCase):
    """The 'Series' -> 'Theme' rule put the English word "Theme" into every language."""

    def test_series_is_left_alone(self):
        self.assertEqual('Series', sync.apply_replacements('Series', sync.GLOBAL_REPLACEMENTS))
        self.assertNotIn('Series', sync.GLOBAL_REPLACEMENTS)


class TranslationCacheTest(unittest.TestCase):
    """
    The cache is keyed by the English text, so an entry written before a name
    was protected still holds the translated name. It must not be reused.
    """

    def setUp(self):
        sync.set_protected_terms(['Proclaim'])
        self._key, sync.GOOGLE_API_KEY = sync.GOOGLE_API_KEY, 'test-key'
        self._cache, sync._translation_cache = sync._translation_cache, {}

    def tearDown(self):
        sync.set_protected_terms([])
        sync.GOOGLE_API_KEY = self._key
        sync._translation_cache = self._cache

    def test_a_cached_translation_that_dropped_a_term_is_not_reused(self):
        from unittest import mock

        sync._translation_cache[sync.get_cache_key('System - Proclaim', 'es')] = 'Sistema - Proclamar'
        engine = _EchoEngine()
        flags = []

        with mock.patch('urllib.request.urlopen', engine), mock.patch('time.sleep'):
            result = sync.translate_batch(['System - Proclaim'], 'es', 'en', flags)

        self.assertEqual(['System - Proclaim'], result)
        self.assertEqual([True], flags, 'A validated result that equals the English is still a result.')
        self.assertEqual(1, engine.calls)

    def test_a_fallback_is_flagged(self):
        from unittest import mock

        flags = []

        with mock.patch('urllib.request.urlopen', _EchoEngine(fail=True)), mock.patch('time.sleep'):
            result = sync.translate_batch(['System - Proclaim'], 'es', 'en', flags)

        self.assertEqual(['System - Proclaim'], result)
        self.assertEqual([False], flags)


class RepairLostTermsTest(unittest.TestCase):
    """
    --only-lost-terms re-translates the values that dropped a protected term,
    writes a validated result even when it equals the English, and changes
    nothing else in the project.
    """

    SOURCE = 'SERIES_TITLE="Series"\nPLG_TITLE="System - Proclaim"\nGREETING="Hello"\n'
    TARGET = '; header kept\nSERIES_TITLE = "Reihe"\nPLG_TITLE = "System - Verkünden"\nGREETING="Hallo"\nOBSOLETE="x"\n'

    def setUp(self):
        import tempfile

        sync.set_protected_terms(['Proclaim'])
        self._key, sync.GOOGLE_API_KEY = sync.GOOGLE_API_KEY, 'test-key'
        self._cache, sync._translation_cache = sync._translation_cache, {}
        self._sources, sync._source_cache = sync._source_cache, {}

        self.root = tempfile.mkdtemp()
        lang = os.path.join(self.root, 'plugin', 'language')

        for tag, name, text in (('en-GB', 'en-GB.plg_x.ini', self.SOURCE), ('de-DE', 'de-DE.plg_x.ini', self.TARGET)):
            os.makedirs(os.path.join(lang, tag))
            with open(os.path.join(lang, tag, name), 'w', encoding='utf-8') as f:
                f.write(text)

        # Build output is never touched.
        os.makedirs(os.path.join(self.root, 'build', 'dist', 'language', 'en-GB'))
        os.makedirs(os.path.join(self.root, 'build', 'dist', 'language', 'de-DE'))
        with open(os.path.join(self.root, 'build', 'dist', 'language', 'en-GB', 'en-GB.x.ini'), 'w', encoding='utf-8') as f:
            f.write('A="Proclaim"\n')
        with open(os.path.join(self.root, 'build', 'dist', 'language', 'de-DE', 'de-DE.x.ini'), 'w', encoding='utf-8') as f:
            f.write('A="Verkünden"\n')

    def tearDown(self):
        import shutil

        shutil.rmtree(self.root)
        sync.set_protected_terms([])
        sync.GOOGLE_API_KEY = self._key
        sync._translation_cache = self._cache
        sync._source_cache = self._sources

    def _snapshot(self):
        files = {}

        for dirpath, _, names in os.walk(self.root):
            for name in names:
                path = os.path.join(dirpath, name)
                with open(path, encoding='utf-8') as f:
                    files[os.path.relpath(path, self.root)] = f.read()

        return files

    def test_report_changes_nothing(self):
        before = self._snapshot()

        found, repaired, unrepaired = sync.repair_lost_terms(self.root, write=False)

        self.assertEqual((1, 0, []), (found, repaired, unrepaired))
        self.assertEqual(before, self._snapshot())

    def test_only_the_lost_term_is_rewritten(self):
        from unittest import mock

        before = self._snapshot()

        with mock.patch('urllib.request.urlopen', _EchoEngine()), mock.patch('time.sleep'):
            found, repaired, unrepaired = sync.repair_lost_terms(self.root, write=True)

        after = self._snapshot()
        target = os.path.join('plugin', 'language', 'de-DE', 'de-DE.plg_x.ini')

        self.assertEqual((1, 1, []), (found, repaired, unrepaired))
        self.assertEqual(self.TARGET.replace('System - Verkünden', 'System - Proclaim'), after[target],
                         'Only the value changes; the spacing, the header, the obsolete key and every other line stay.')
        self.assertEqual({k: v for k, v in before.items() if k != target}, {k: v for k, v in after.items() if k != target},
                         'No other file changes, and none is created.')
        self.assertEqual({}, sync._source_cache, 'The source cache is left alone.')

    def test_a_fallback_is_never_written(self):
        from unittest import mock

        before = self._snapshot()

        with mock.patch('urllib.request.urlopen', _EchoEngine(fail=True)), mock.patch('time.sleep'):
            found, repaired, unrepaired = sync.repair_lost_terms(self.root, write=True)

        self.assertEqual((1, 0), (found, repaired))
        self.assertEqual([os.path.join('plugin', 'language', 'de-DE', 'de-DE.plg_x.ini') + ': PLG_TITLE'], unrepaired)
        self.assertEqual(before, self._snapshot())



class EscapeIniQuotesTest(unittest.TestCase):
    """
    Joomla turns \" into " and nothing else, so a quote inside a value has to
    be written \".
    """

    def test_a_plain_quote_is_escaped(self):
        self.assertEqual('„Local\\" čte', sync.escape_ini_quotes('„Local" čte'))

    def test_an_escaped_quote_is_left_alone(self):
        self.assertEqual('Say \\"hi\\" now', sync.escape_ini_quotes('Say \\"hi\\" now'))

    def test_text_without_quotes_is_unchanged(self):
        self.assertEqual('Vyberte zdroj', sync.escape_ini_quotes('Vyberte zdroj'))


class SyncWritesEscapedQuotesTest(unittest.TestCase):
    """
    A quote the engine returns is written as \", reads back as written, and
    the next sync finds nothing to do. If reading and writing didn't invert
    each other, every sync would translate the string again.
    """

    SOURCE = 'COM_X_KEEP="Stays"\nCOM_X_PROVIDER="Choose how to fetch the text. \\"Local\\" reads your database."\n'
    TARGET = 'COM_X_KEEP="Zůstává"\n'
    ENGINE = 'Vyberte, jak se má načítat text Písma. „Local" čte z vaší databáze.'
    WRITTEN = 'Vyberte, jak se má načítat text Písma. „Local\\" čte z vaší databáze.'

    def setUp(self):
        import tempfile

        self._key, sync.GOOGLE_API_KEY = sync.GOOGLE_API_KEY, 'test-key'
        self._auto, sync.AUTO_TRANSLATE = sync.AUTO_TRANSLATE, True
        self._force, sync.FORCE_RETRANSLATE = sync.FORCE_RETRANSLATE, False

        self.root = tempfile.mkdtemp()
        self.source = os.path.join(self.root, 'en-GB.com_x.ini')
        self.target = os.path.join(self.root, 'cs-CZ.com_x.ini')

        for path, text in ((self.source, self.SOURCE), (self.target, self.TARGET)):
            with open(path, 'w', encoding='utf-8') as f:
                f.write(text)

    def tearDown(self):
        import shutil

        shutil.rmtree(self.root)
        sync.GOOGLE_API_KEY = self._key
        sync.AUTO_TRANSLATE = self._auto
        sync.FORCE_RETRANSLATE = self._force

    def _target(self):
        with open(self.target, encoding='utf-8') as f:
            return f.read()

    def test_the_quote_is_escaped_and_reads_back_as_written(self):
        from unittest import mock

        with mock.patch.object(sync, 'translate_batch', return_value=[self.ENGINE]), mock.patch('builtins.print'):
            sync.sync_keys(self.source, self.target, 'cs-CZ')

        self.assertIn('COM_X_PROVIDER="' + self.WRITTEN + '"\n', self._target())
        self.assertEqual(self.WRITTEN, sync.parse_ini_file(self.target)[1]['COM_X_PROVIDER'])

    def test_a_second_sync_changes_nothing(self):
        from unittest import mock

        with mock.patch.object(sync, 'translate_batch', return_value=[self.ENGINE]), mock.patch('builtins.print'):
            sync.sync_keys(self.source, self.target, 'cs-CZ')

        written = self._target()
        again = AssertionError('The second sync translated again.')

        with mock.patch.object(sync, 'translate_batch', side_effect=again), mock.patch('builtins.print'):
            sync.sync_keys(self.source, self.target, 'cs-CZ')

        self.assertEqual(written, self._target())


if __name__ == '__main__':
    unittest.main()
