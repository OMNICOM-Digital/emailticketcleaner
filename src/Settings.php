<?php

/**
 * -------------------------------------------------------------------------
 * Email Ticket Cleaner plugin for GLPI
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2026 OMNICOM s.r.o.
 * @license   GPL-3.0-or-later https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://github.com/OMNICOM-Digital/emailticketcleaner
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Emailticketcleaner;

use Config;
use Throwable;

/**
 * Plugin settings, stored in GLPI's core configuration table (context "plugin:emailticketcleaner").
 *
 * Deliberately NOT a CommonDBTM/CommonGLPI subclass: GLPI 12 declares typed core properties
 * (`public static string $rightname`, ...) that GLPI 11 declares untyped, and a subclass that redeclares
 * them fatals on one of the two versions (PROJECT-REFERENCE §7 G1).
 *
 * Core API used, identical on 11.0/bugfixes and 12.0/bugfixes (§7 G5):
 * - Config::getConfigurationValues(string $context, array $names = []): array
 * - Config::setConfigurationValues(string $context, array $values = []): void
 * - Config::deleteConfigurationValues(string $context, array $values = []): void
 */
final class Settings
{
    public const CONTEXT = 'plugin:emailticketcleaner';

    /** Plugin right, used by the settings page and the rule list (Rule::$rightname). */
    public const RIGHT = 'plugin_emailticketcleaner_config';

    /** Feature switches (PROJECT-REFERENCE §3). */
    public const SIGNATURE_MARKERS = 'signature_markers_enabled';
    public const QUOTE_MARKERS     = 'quote_markers_enabled';
    public const SIGNOFF_RULES     = 'signoff_rules_enabled';
    public const FORMATTING_STRIP  = 'formatting_strip_enabled';
    public const DROP_CUT_IMAGES   = 'drop_cut_images_enabled';
    public const BLOCK_MARKERS     = 'block_markers_enabled';

    /** Lists, stored as text, one entry per line. */
    public const SIGNATURE_MARKER_LIST = 'signature_markers';
    public const QUOTE_MARKER_LIST     = 'quote_markers';
    public const SIGNOFF_LIST          = 'signoff_phrases';
    public const BLOCK_MARKER_LIST     = 'block_markers';

    /** Lists holding selectors (validated with Selector on save). */
    public const SELECTOR_LISTS = [self::SIGNATURE_MARKER_LIST, self::QUOTE_MARKER_LIST, self::BLOCK_MARKER_LIST];

    /** Fail-safe: minimum characters of visible text that must remain, otherwise keep the original (04 P3). */
    public const MIN_REMAINING_CHARS = 'min_remaining_chars';

    /** Version of the shipped defaults last applied (one-time default changes on upgrade, context/02 hook.php). */
    public const DEFAULTS_VERSION = 'defaults_version';

    /** Current version of the shipped defaults: 1 = 1.0.0, 2 = 1.1.0. */
    public const CURRENT_DEFAULTS = 2;

    /**
     * List entries added to the shipped defaults per defaults version. On update, installDefaults() adds to the
     * stored lists only the entries of versions newer than the stored one: entries an admin removed stay removed.
     *
     * @var array<int, array<string, list<string>>>
     */
    private const ADDED_DEFAULTS = [
        2 => [
            // Outlook renames ids in received mail ("x_" per quoting level): the quoted messages' own signatures
            // and the boundaries between them (finding F-08).
            self::SIGNATURE_MARKER_LIST => ['[id^=x_][id*=_Signature]'],
            self::QUOTE_MARKER_LIST     => ['[id^=x_][id*=_appendonsend]', '[id^=x_][id*=_divRplyFwdMsg]'],
            self::SIGNOFF_LIST          => [
                // French
                'Cordialement', 'Bien cordialement', 'Bien à vous', 'Meilleures salutations',
                'Envoyé de mon iPhone', 'Envoyé de mon iPad',
                // Spanish
                'Saludos', 'Un saludo', 'Saludos cordiales', 'Atentamente', 'Enviado desde mi iPhone',
                // Italian
                'Cordiali saluti', 'Distinti saluti', 'Saluti', 'Inviato da iPhone',
                // Dutch
                'Met vriendelijke groet', 'Met vriendelijke groeten', 'Vriendelijke groet', 'Mvg', 'Groeten',
                'Verstuurd vanaf mijn iPhone',
                // Portuguese
                'Atenciosamente', 'Cumprimentos', 'Melhores cumprimentos', 'Com os melhores cumprimentos',
                'Enviado do meu iPhone',
                // Polish
                'Pozdrawiam', 'Pozdrawiam serdecznie', 'Serdecznie pozdrawiam', 'Z poważaniem',
                // Hungarian
                'Üdvözlettel', 'Tisztelettel', 'Üdv',
                // Czech and Slovak (closings in 1.0.0)
                'S úctou', 'Odesláno z iPhonu', 'Odoslané z iPhonu',
                // Croatian, Bosnian, Serbian (Latin and Cyrillic), Slovenian
                'Lijep pozdrav', 'Srdačan pozdrav', 'S poštovanjem', 'Pozdrav', 'Srdačno', 'Lep pozdrav',
                'Срдачан поздрав', 'С поштовањем', 'Lepo pozdravljeni', 'S spoštovanjem',
            ],
        ],
    ];

    /** Bounds for list input (04 P2/P7). */
    public const MAX_LIST_ENTRIES   = 200;
    public const MAX_ENTRY_LENGTH   = 200;

    /** @var array<string, string>|null Per-request cache; the mail collector imports many messages per run. */
    private static ?array $cache = null;

    /**
     * Shipped defaults: the 1.0.0 lists plus the entries added since (ADDED_DEFAULTS).
     *
     * @return array<string, string>
     */
    public static function getDefaults(): array
    {
        $defaults = self::getDefaultsV1();
        foreach (self::ADDED_DEFAULTS as $added) {
            foreach ($added as $list => $entries) {
                $defaults[$list] = implode("\n", self::normaliseList($defaults[$list] . "\n" . implode("\n", $entries)));
            }
        }
        $defaults[self::DEFAULTS_VERSION] = (string) self::CURRENT_DEFAULTS;
        return $defaults;
    }

    /**
     * The defaults as shipped in 1.0.0 (defaults version 1). Reviewed against the client samples.
     *
     * @return array<string, string>
     */
    private static function getDefaultsV1(): array
    {
        return [
            self::SIGNATURE_MARKERS => '1',
            self::QUOTE_MARKERS     => '1',
            self::SIGNOFF_RULES     => '1',
            self::FORMATTING_STRIP  => '1',
            self::DROP_CUT_IMAGES   => '1',
            self::BLOCK_MARKERS     => '1',
            // Start of the signature: it and everything after it is cut. Reviewed against the client samples
            // (Outlook web/new/mobile, Apple Mail iOS, Edison) plus known Gmail / Thunderbird / Apple Mail markers.
            self::SIGNATURE_MARKER_LIST => implode("\n", [
                '#Signature',
                '#ms-outlook-mobile-signature',
                '#lineBreakAtBeginningOfSignature',
                '#AppleMailSignature',
                '#edo-signature',
                '.gmail_signature',
                '.moz-signature',
            ]),
            // Start of a quoted reply or forward: it and everything after it is cut.
            self::QUOTE_MARKER_LIST => implode("\n", [
                '#appendonsend',
                '#divRplyFwdMsg',
                '#ms-outlook-mobile-body-separator-line',
                '#mail-editor-reference-message-container',
                'blockquote[type=cite]',
                '#edo-original',
                '.gmail_quote',
                '.gmail_quote_container',
                '.moz-cite-prefix',
                '.yahoo_quoted',
            ]),
            // Removed on their own, wherever they are (e.g. banners added by mail gateways).
            self::BLOCK_MARKER_LIST => implode("\n", [
                // Microsoft 365 "You don't often get email from ... Learn why this is important"
                'table:has(a[href*=LearnAboutSenderIdentification])',
            ]),
            // Cut from the phrase when it stands on its own line (closings and mail-app footers).
            self::SIGNOFF_LIST => implode("\n", [
                'Med vennlig hilsen',
                'Vennlig hilsen',
                'Mvh',
                'Best regards',
                'Kind regards',
                'Regards',
                'S pozdravom',
                'S pozdravem',
                'Sendt fra min iPhone',
                'Sendt fra min iPad',
                'Sent from my iPhone',
                'Sent from my iPad',
                'Hent Outlook for iOS',
                'Get Outlook for iOS',
                'Get Outlook for Android',
            ]),
            self::MIN_REMAINING_CHARS => '1',
            self::DEFAULTS_VERSION    => '1',
        ];
    }

    /**
     * Current settings: stored values over defaults.
     *
     * Fail closed (04 G7): if the configuration cannot be read, the caller must not clean.
     *
     * @return array<string, string>|null null when the configuration could not be read
     */
    public static function getAll(): ?array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        try {
            $stored = Config::getConfigurationValues(self::CONTEXT);
        } catch (Throwable $e) {
            return null;
        }
        if (!is_array($stored) || $stored === []) {
            // Not installed / config removed: no cleaning (04 G7).
            return null;
        }
        $values = self::getDefaults();
        foreach ($values as $name => $default) {
            if (isset($stored[$name]) && is_scalar($stored[$name])) {
                $values[$name] = (string) $stored[$name];
            }
        }
        return self::$cache = $values;
    }

    public static function isEnabled(array $settings, string $switch): bool
    {
        return ($settings[$switch] ?? '0') === '1';
    }

    /**
     * Split a stored list into entries.
     *
     * @return list<string>
     */
    public static function getList(array $settings, string $name): array
    {
        return self::normaliseList((string) ($settings[$name] ?? ''));
    }

    /**
     * Normalise a textarea list: trim, drop empty, dedupe, bound count and length (04 P2/P7).
     *
     * @return list<string>
     */
    public static function normaliseList(string $text): array
    {
        $entries = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || mb_strlen($line) > self::MAX_ENTRY_LENGTH) {
                continue;
            }
            $entries[$line] = $line;
            if (count($entries) >= self::MAX_LIST_ENTRIES) {
                break;
            }
        }
        return array_values($entries);
    }

    /**
     * Validate and store values posted from the settings form. Unknown keys are ignored.
     *
     * @param array<string, mixed> $input
     * @return list<string> marker entries refused as invalid selectors (not saved)
     */
    public static function save(array $input): array
    {
        $values = [];
        $switches = [
            self::SIGNATURE_MARKERS, self::QUOTE_MARKERS, self::BLOCK_MARKERS, self::SIGNOFF_RULES,
            self::FORMATTING_STRIP, self::DROP_CUT_IMAGES,
        ];
        foreach ($switches as $switch) {
            $values[$switch] = !empty($input[$switch]) ? '1' : '0';
        }
        $rejected = [];
        foreach ([self::SIGNATURE_MARKER_LIST, self::QUOTE_MARKER_LIST, self::BLOCK_MARKER_LIST, self::SIGNOFF_LIST] as $list) {
            if (isset($input[$list]) && is_string($input[$list])) {
                $entries = self::normaliseList($input[$list]);
                if (in_array($list, self::SELECTOR_LISTS, true)) {
                    $valid    = array_values(array_filter($entries, [Selector::class, 'isValid']));
                    $rejected = array_merge($rejected, array_diff($entries, $valid));
                    $entries  = $valid;
                }
                $values[$list] = implode("\n", $entries);
            }
        }
        if (isset($input[self::MIN_REMAINING_CHARS]) && is_numeric($input[self::MIN_REMAINING_CHARS])) {
            $values[self::MIN_REMAINING_CHARS] = (string) max(1, min(1000, (int) $input[self::MIN_REMAINING_CHARS]));
        }
        Config::setConfigurationValues(self::CONTEXT, $values);
        self::$cache = null;

        return $rejected;
    }

    /**
     * Install / update: write defaults for keys that are not stored yet, then add to the stored lists the entries
     * shipped since the stored defaults version (ADDED_DEFAULTS). Never changes or removes an admin's entries or
     * switches, and never re-adds an entry of an older defaults version.
     */
    public static function installDefaults(): void
    {
        $stored  = Config::getConfigurationValues(self::CONTEXT);
        $stored  = is_array($stored) ? $stored : [];
        $missing = array_diff_key(self::getDefaults(), $stored);
        if ($missing !== []) {
            Config::setConfigurationValues(self::CONTEXT, $missing);
        }

        // A fresh install got the current defaults (and version) above; only an older install is brought up.
        if ($stored === []) {
            $from = self::CURRENT_DEFAULTS;
        } elseif (isset($stored[self::DEFAULTS_VERSION]) && is_numeric($stored[self::DEFAULTS_VERSION])) {
            $from = (int) $stored[self::DEFAULTS_VERSION];
        } else {
            $from = 1;
        }
        if ($from < self::CURRENT_DEFAULTS) {
            $values = [self::DEFAULTS_VERSION => (string) self::CURRENT_DEFAULTS];
            foreach (self::ADDED_DEFAULTS as $version => $added) {
                if ($version <= $from) {
                    continue;
                }
                foreach ($added as $list => $entries) {
                    $current       = $values[$list] ?? (string) ($stored[$list] ?? '');
                    $values[$list] = implode("\n", self::normaliseList($current . "\n" . implode("\n", $entries)));
                }
            }
            Config::setConfigurationValues(self::CONTEXT, $values);
        }
        self::$cache = null;
    }

    public static function uninstall(): void
    {
        Config::deleteConfigurationValues(self::CONTEXT, array_keys(self::getDefaults()));
        self::$cache = null;
    }
}
