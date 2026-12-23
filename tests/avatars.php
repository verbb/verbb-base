<?php

use craft\elements\User;
use verbb\base\helpers\Avatar;
use verbb\base\web\twig\Extension;

use Twig\Environment;
use Twig\Loader\ArrayLoader;

// Runs against Craft's real user element and HTML helper, without a database.
$vendorPath = getenv('VERBB_BASE_CRAFT_VENDOR') ?: dirname(__DIR__) . '/vendor';

if (!is_file($vendorPath . '/autoload.php')) {
    throw new RuntimeException('Set VERBB_BASE_CRAFT_VENDOR to a Craft 5 vendor directory.');
}

$loader = require $vendorPath . '/autoload.php';
$loader->addPsr4('verbb\\base\\', dirname(__DIR__) . '/src', true);
// An installed Verbb Base's classmap would otherwise load its own copies.
$loader->addClassMap([
    Avatar::class => dirname(__DIR__) . '/src/helpers/Avatar.php',
    Extension::class => dirname(__DIR__) . '/src/web/twig/Extension.php',
]);
require $vendorPath . '/yiisoft/yii2/Yii.php';
require $vendorPath . '/craftcms/cms/src/Craft.php';

function avatarAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function avatarUser(int $id, bool $active, bool $pending = false, bool $trashed = false): User
{
    // Skips the element's own setup, which needs an application.
    $user = (new ReflectionClass(User::class))->newInstanceWithoutConstructor();
    $user->id = $id;
    $user->active = $active;
    $user->pending = $pending;
    $user->trashed = $trashed;

    return $user;
}

// Someone with an account is filled, and their colour comes from their user ID.
avatarAssert(Avatar::html('Alex Morgan', avatarUser(12, true)) === '<span class="vui-avatar vui-avatar--color-4" aria-hidden="true">AM</span>', 'An active user must be filled in their colour.');
avatarAssert(Avatar::accountId(avatarUser(12, false, true)) === 12, 'A pending user has an account.');
avatarAssert(Avatar::html('Alex Morgan', 12) === Avatar::html('Alex Morgan', avatarUser(12, true)), 'A user ID must match its element.');
avatarAssert(Avatar::colorIndex(16) === 0 && Avatar::colorIndex(23) === 7, 'Colours must follow the user ID modulo eight.');

// Everyone else is outlined, including the inactive users Craft Commerce creates for guests.
foreach ([null, 0, -8, avatarUser(12, false), avatarUser(12, true, false, true)] as $account) {
    avatarAssert(Avatar::html('Jordan Price', $account) === '<span class="vui-avatar vui-avatar--outlined" aria-hidden="true">JP</span>', 'Someone without an account must be outlined.');
}

// The same cases as Plugin Kit's test-avatar.mjs, so the server and browser agree.
foreach ([
    'Alex Morgan' => 'AM', '  mary  wells watson ' => 'MW', 'Cher' => 'C', 'sam@example.test' => 'S', 'élodie øst' => 'ÉØ',
    '王 小明' => '王小', '𝒜da 𝒷ee' => '𝒜𝒷', '0 zero' => '0Z', '' => '?', '   ' => '?',
] as $name => $expected) {
    avatarAssert(Avatar::initials($name) === $expected, "Unexpected initials for “{$name}”.");
}
avatarAssert(Avatar::initials(null) === '?', 'No name must give a question mark.');

// Sizes, photos and icons.
avatarAssert(str_contains(Avatar::html('A', 1, ['size' => 48]), 'class="vui-avatar vui-avatar--48 vui-avatar--color-1"'), 'A size must add its class.');
avatarAssert(Avatar::html('A', 1, ['size' => 32]) === Avatar::html('A', 1) && Avatar::html('A', 1, ['size' => 40]) === Avatar::html('A', 1), 'The default and unknown sizes must be 32px.');
avatarAssert(Avatar::html('A', 1, ['photo' => '/a.jpg?x=1&y="']) === '<span class="vui-avatar vui-avatar--photo" aria-hidden="true"><img src="/a.jpg?x=1&amp;y=&quot;" alt=""></span>', 'A photo must replace the initials and be encoded.');
avatarAssert(Avatar::html('A', 1, ['photo' => null]) === Avatar::html('A', 1), 'No photo must leave the initials.');
avatarAssert(Avatar::html(null, null, ['icon' => '<svg></svg>']) === '<span class="vui-avatar vui-avatar--icon" aria-hidden="true"><svg></svg></span>', 'An icon must stand in for a person.');
avatarAssert(str_contains(Avatar::html('<b> &'), '>&lt;&amp;<'), 'Initials must be encoded.');

// Twig returns markup, so templates don't need `|raw`.
$twig = new Environment(new ArrayLoader(['t' => "{{ verbbAvatar('Alex Morgan', user, {size: 24}) }}"]), ['autoescape' => 'html']);
$twig->addExtension(new Extension());
avatarAssert($twig->render('t', ['user' => avatarUser(12, true)]) === Avatar::html('Alex Morgan', 12, ['size' => 24]), 'Twig must output the same markup unescaped.');

// The generated styles, and the build that ships, cover every colour and size the helper can output.
foreach (['src/avatars.css', 'dist/verbb-ui.css'] as $file) {
    $css = file_get_contents(dirname(__DIR__) . '/src/web/assets/cp/' . $file);
    avatarAssert(preg_match_all('/\.vui-avatar--color-(\d+)\s*\{/', $css, $colors) === Avatar::COLORS && array_map('intval', $colors[1]) === range(0, Avatar::COLORS - 1), "$file must style every colour.");
    preg_match_all('/\.vui-avatar--(\d+)\s*\{/', $css, $sizes);
    avatarAssert(array_map('intval', $sizes[1]) === array_values(array_diff(Avatar::SIZES, [Avatar::DEFAULT_SIZE])), "$file must style every size.");
}
$design = file_get_contents(dirname(__DIR__) . '/src/web/assets/cp/src/avatars.css');
avatarAssert(str_contains($design, 'width: ' . Avatar::DEFAULT_SIZE . 'px;'), 'The default size must match the styles.');

echo "Avatars fixture passed.\n";
