<?php

use craft\helpers\DateTimeHelper;
use craft\i18n\Formatter;
use craft\i18n\I18N;
use craft\i18n\Locale;
use verbb\base\helpers\Dates;
use verbb\base\helpers\PluginKit;
use verbb\base\web\twig\Extension;

// Runs Craft's real formatter and translator against a minimal application set to Melbourne time, without a database.
$vendorPath = getenv('VERBB_BASE_CRAFT_VENDOR') ?: dirname(__DIR__) . '/vendor';

if (!is_file($vendorPath . '/autoload.php')) {
    throw new RuntimeException('Set VERBB_BASE_CRAFT_VENDOR to a Craft 5.10+ vendor directory.');
}

$loader = require $vendorPath . '/autoload.php';
$loader->addPsr4('verbb\\base\\', dirname(__DIR__) . '/src', true);
// An installed Verbb Base's classmap would otherwise load its own copies.
$loader->addClassMap([
    Dates::class => dirname(__DIR__) . '/src/helpers/Dates.php',
    PluginKit::class => dirname(__DIR__) . '/src/helpers/PluginKit.php',
    Extension::class => dirname(__DIR__) . '/src/web/twig/Extension.php',
]);
require $vendorPath . '/yiisoft/yii2/Yii.php';
require $vendorPath . '/craftcms/cms/src/Craft.php';

final class DatesFixtureApp extends yii\base\Component
{
    public string $language = 'en-US';
    public string $sourceLanguage = 'en-US';
    public string $charset = 'UTF-8';

    private I18N $_i18n;
    private Locale $_locale;
    private Formatter $_formatter;

    public function initialize(): void
    {
        $this->_i18n = new I18N();
        $this->_locale = new Locale('en-US');
        // Craft's own formatter for the locale, which gives the short date a four-digit year.
        $this->_formatter = $this->_locale->getFormatter();
        $this->_formatter->timeZone = $this->getTimeZone();
    }

    public function getTimeZone(): string
    {
        return 'Australia/Melbourne';
    }

    public function getI18n(): I18N
    {
        return $this->_i18n;
    }

    public function getLocale(): Locale
    {
        return $this->_locale;
    }

    public function getFormatter(): Formatter
    {
        return $this->_formatter;
    }

    public function getConfig(): object
    {
        return new class() {
            public function getGeneral(): object
            {
                return (object)['devMode' => false, 'translationDebugOutput' => false];
            }
        };
    }
}

function datesAssert(mixed $expected, mixed $actual, string $message): void
{
    // ICU puts a narrow no-break space before AM and PM.
    $normalize = fn($value) => is_string($value) ? str_replace(["\u{202F}", "\u{00A0}"], ' ', $value) : $value;

    if ($normalize($expected) !== $normalize($actual)) {
        throw new RuntimeException($message . ' Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . '.');
    }
}

// A site with no translations of its own.
Craft::setAlias('@translations', sys_get_temp_dir() . '/verbb-base-dates-no-translations');

$app = new DatesFixtureApp();
Craft::$app = $app;
$app->initialize();
PluginKit::registerTranslationSource();

// 7:00 AM on Monday 14 December in Melbourne, which is still Sunday in UTC.
DateTimeHelper::pause(new DateTime('2026-12-13T20:00:00Z'));

try {
    // A database string has no zone and is read as UTC, then moved to Craft's time zone.
    $date = Dates::toDateTime('2026-12-13 19:30:00');
    datesAssert('2026-12-14 06:30 Australia/Melbourne', $date->format('Y-m-d H:i e'), 'Database strings must be read as UTC.');
    datesAssert('2026-12-14 06:30', Dates::toDateTime('2026-12-14T06:30:00+11:00')->format('Y-m-d H:i'), 'An offset in the string must win.');
    datesAssert('2026-12-14 06:30', Dates::toDateTime(strtotime('2026-12-13 19:30:00 UTC'))->format('Y-m-d H:i'), 'Unix timestamps must be supported.');
    datesAssert('2026-12-14 06:30', Dates::toDateTime((string)strtotime('2026-12-13 19:30:00 UTC'))->format('Y-m-d H:i'), 'Numeric strings are Unix timestamps.');
    datesAssert(null, Dates::toDateTime(''), 'An empty value has no date.');
    datesAssert(null, Dates::toDateTime('not a date'), 'An invalid value has no date.');

    // Full and day-only formats.
    datesAssert('12/14/2026, 6:30 AM AEDT', Dates::full('2026-12-13 19:30:00'), 'The full date must include the time zone.');
    datesAssert('12/14/2026', Dates::day('2026-12-13 19:30:00'), 'The day must be the short date.');
    datesAssert('Dec 14, 2026', Dates::day('2026-12-13 19:30:00', Locale::LENGTH_MEDIUM), 'The day can be medium.');
    datesAssert('2026-12-14T06:30:00+11:00', Dates::iso('2026-12-13 19:30:00'), 'The ISO value must be in Craft\'s time zone.');
    datesAssert('', Dates::full(null), 'An empty value formats as nothing.');

    // The list format matches Craft's index columns, with days and weekdays in Melbourne, not UTC.
    datesAssert('6:30 AM', Dates::list('2026-12-13 19:30:00'), 'Today must show the time.');
    datesAssert('Yesterday', Dates::list('2026-12-13T12:00:00Z'), 'Yesterday must follow Melbourne\'s midnight.');
    datesAssert('Friday', Dates::list(new DateTime('2026-12-10T21:00:00Z')), 'A UTC date must name Melbourne\'s weekday.');
    datesAssert('Friday', Dates::list(strtotime('2026-12-10T21:00:00Z')), 'A Unix timestamp must name Melbourne\'s weekday.');
    datesAssert('11/30/2026', Dates::list('2026-11-30 01:00:00'), 'Older dates must show the short date.');
    datesAssert('12/20/2026', Dates::list('2026-12-20 00:00:00'), 'Later days must show the short date.');

    // Elapsed time.
    datesAssert('Just now', Dates::elapsed('2026-12-13 19:59:30'), 'Under a minute is just now.');
    datesAssert('1 minute ago', Dates::elapsed('2026-12-13 19:59:00'), 'One minute is singular.');
    datesAssert('30 minutes ago', Dates::elapsed('2026-12-13 19:30:00'), 'Minutes within the hour.');
    datesAssert('1 hour ago', Dates::elapsed('2026-12-13 19:00:00'), 'One hour is singular.');
    datesAssert('4 hours ago', Dates::elapsed('2026-12-13 16:00:00'), 'Hours within the day.');
    datesAssert('Yesterday', Dates::elapsed('2026-12-13 12:00:00'), 'Yesterday follows Melbourne\'s midnight, even within a day.');
    datesAssert('3 days ago', Dates::elapsed('2026-12-10 21:00:00'), 'Days within the week.');
    datesAssert('11/30/2026', Dates::elapsed('2026-11-30 01:00:00'), 'After a week, the short date.');
    datesAssert('1:15 PM', Dates::elapsed('2026-12-14 02:15:00'), 'Later today shows its time.');
    datesAssert('12/20/2026', Dates::elapsed('2026-12-20 00:00:00'), 'A later day shows its date.');

    // The `<time>` element, which the `verbbDate()` Twig function returns.
    datesAssert(
        '<time title="12/14/2026, 6:30 AM AEDT" datetime="2026-12-14T06:30:00+11:00">6:30 AM</time>',
        Dates::html('2026-12-13 19:30:00'),
        'The list element must carry the ISO value and full title.',
    );
    datesAssert(
        '<time datetime="2026-12-14T06:30:00+11:00">12/14/2026, 6:30 AM AEDT</time>',
        Dates::html('2026-12-13 19:30:00', 'full'),
        'The full element needs no title.',
    );
    datesAssert('', Dates::html(null), 'An empty value renders nothing.');
    datesAssert(Dates::html('2026-12-13 19:30:00', 'elapsed'), (string)(new Extension())->date('2026-12-13 19:30:00', 'elapsed'), 'The Twig function must match.');

    // The words come from the shared `plugin-kit` category, so a site's translation of Plugin Kit's strings applies.
    $source = $app->getI18n()->translations[PluginKit::TRANSLATION_CATEGORY] ?? null;
    datesAssert(true, $source !== null, 'The plugin-kit category must be registered.');

    foreach (['Just now', '1 minute ago', '{count} minutes ago', '1 hour ago', '{count} hours ago', 'Yesterday', '{count} days ago'] as $message) {
        datesAssert(true, in_array($message, PluginKit::translationMessages(), true), "\"{$message}\" must be a Plugin Kit string.");
    }
} finally {
    DateTimeHelper::resume();
}

echo "Dates passed.\n";
