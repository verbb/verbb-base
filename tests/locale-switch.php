<?php

// Run against an installed Craft 5 project's dependencies without booting its application or database.
$autoload = getenv('CRAFT_VENDOR_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Set CRAFT_VENDOR_AUTOLOAD to a Craft 5 project's vendor/autoload.php.\n");
    exit(1);
}
$loader = require $autoload;
$loader->addClassMap([verbb\base\helpers\Locale::class => dirname(__DIR__) . '/src/helpers/Locale.php']);
require_once dirname($autoload) . '/yiisoft/yii2/Yii.php';
require_once dirname($autoload) . '/craftcms/cms/src/Craft.php';

use craft\i18n\Formatter;
use craft\i18n\Locale as CraftLocale;
use verbb\base\helpers\Locale;

final class TestI18n
{
    public function getLocaleById(string $id): CraftLocale { return new CraftLocale($id); }
    public function translate(string $category, string $message): string { return $message; }
}

final class TestApp extends yii\di\ServiceLocator
{
    public string $charset = 'UTF-8';
    public string $language = 'en-US';
    public string $timeZone = 'UTC';
    public function getI18n(): TestI18n { return new TestI18n(); }
    public function getLocale(): CraftLocale { return $this->get('locale'); }
    public function getFormatter(): Formatter { return $this->get('formatter'); }
}

function same($expected, $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

// The same component definitions as Craft's `src/config/app.php`
function app(array $components = []): TestApp
{
    Craft::$app = new TestApp(['components' => $components + [
        'formatter' => fn() => Craft::$app->get('formattingLocale')->getFormatter(),
        'formattingLocale' => fn() => new CraftLocale('en-US'),
        'locale' => fn() => new CraftLocale(Craft::$app->language),
    ]]);

    return Craft::$app;
}

$locale = static fn(): string => Craft::$app->getFormatter()->locale;
$inside = static function(string $language, ?string $formattingLocale = null) use ($locale): string {
    $result = '';
    Locale::switchAppLanguage($language, $formattingLocale, function() use (&$result, $locale) { $result = $locale(); });

    return $result;
};

// Each switch formats dates and numbers for its own language, whichever came first.
app();
same('de-DE', $inside('de-DE'));
same('en-US', $locale());
same('fr-FR', $inside('fr-FR'));
same('sv-SE', $inside('de-DE', 'sv-SE'));
same('en-US', $locale());

// A formatter that's already in use comes back as it was, including anything set on it.
$formatter = app()->getFormatter();
$formatter->timeZone = 'Australia/Melbourne';
same('de-DE', $inside('de-DE'));
same(true, Craft::$app->getFormatter() === $formatter);
same('Australia/Melbourne', Craft::$app->getFormatter()->timeZone);

// Nested switches each get their own, and the outer one carries on afterwards.
Locale::switchAppLanguage('de-DE', null, function() use ($inside, $locale) {
    same('de-DE', $locale());
    same('fr-FR', $inside('fr-FR'));
    same('de-DE', $locale());
});
same(true, Craft::$app->getFormatter() === $formatter);

// The formatter is put back when the callback fails.
try {
    Locale::switchAppLanguage('de-DE', null, function() use ($locale) { $locale(); throw new LogicException('stop'); });
} catch (LogicException) {
}
same(true, Craft::$app->getFormatter() === $formatter);

// A formatter set in `config/app.php` stays in charge.
app(['formatter' => ['class' => Formatter::class, 'locale' => 'nl-NL']]);
same('nl-NL', $inside('de-DE'));
same('nl-NL', $locale());

echo "Locale switch checks passed on PHP " . PHP_VERSION . ".\n";
