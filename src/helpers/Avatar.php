<?php
namespace verbb\base\helpers;

use craft\elements\User;
use craft\helpers\Html;

/**
 * A person's photo or initials in a circle, for control panel templates, element indexes and widgets. It's Plugin
 * Kit's `pk-avatar` as plain HTML, so a person looks the same in a Twig template as in a data table.
 *
 * Filled initials are someone with a Craft account, in a colour picked by their user ID. Outlined initials are someone
 * without one, such as a guest or a deleted user. An icon stands for something that isn't a person.
 *
 * Avatars are hidden from screen readers, so always show the person's name beside one. Their styles are in Verbb
 * Base's `CpAsset`, which the page needs to load.
 */
class Avatar
{
    // Static Methods
    // =========================================================================

    /**
     * The options are `size` (20, 24, 32 or 48, and 32 by default), `photo` (a URL, when the person has a photo that
     * may be shown) and `icon` (SVG markup, for something that isn't a person). `icon` isn't encoded, so never pass
     * it anything a user entered.
     *
     * Pass the user element as the account where there is one, so an inactive user shows as a guest. Pass a user ID
     * only when it's already known to belong to someone with an account.
     */
    public static function html(?string $name, User|int|null $account = null, array $options = []): string
    {
        $size = (int)($options['size'] ?? self::DEFAULT_SIZE);
        $classes = ['vui-avatar'];

        if ($size !== self::DEFAULT_SIZE && in_array($size, self::SIZES, true)) {
            $classes[] = "vui-avatar--$size";
        }

        if (!empty($options['icon'])) {
            $classes[] = 'vui-avatar--icon';
            $content = $options['icon'];
        } elseif (!empty($options['photo'])) {
            $classes[] = 'vui-avatar--photo';
            $content = Html::tag('img', '', ['src' => $options['photo'], 'alt' => '']);
        } else {
            $color = self::colorIndex($account);
            $classes[] = $color === null ? 'vui-avatar--outlined' : "vui-avatar--color-$color";
            $content = Html::encode(self::initials($name));
        }

        return Html::tag('span', $content, ['class' => $classes, 'aria-hidden' => 'true']);
    }

    /**
     * The user's ID when they have an account, for `pk-avatar`'s `user-id`, or null when they should be outlined.
     *
     * An account is an active or pending user. Craft Commerce creates an inactive user for every guest who checks
     * out, so having a user element isn't enough.
     */
    public static function accountId(?User $user): ?int
    {
        return $user?->id && !$user->trashed && $user->getIsCredentialed() ? (int)$user->id : null;
    }

    /**
     * Which of the eight colours someone with an account has, from 0 to 7, or null for anyone else.
     */
    public static function colorIndex(User|int|null $account): ?int
    {
        $userId = $account instanceof User ? self::accountId($account) : $account;

        return $userId > 0 ? $userId % self::COLORS : null;
    }

    /**
     * The first letters of a name's first two words, in uppercase, or “?” when there's no name.
     */
    public static function initials(?string $name): string
    {
        $words = preg_split('/\s+/u', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = array_map(static fn(string $word): string => mb_strtoupper(mb_substr($word, 0, 1)), array_slice($words, 0, 2));

        return implode('', $letters) ?: '?';
    }


    // Constants
    // =========================================================================

    // These match the generated `avatars.css`, which `tests/avatars.php` checks.
    public const COLORS = 8;
    public const SIZES = [20, 24, 32, 48];
    public const DEFAULT_SIZE = 32;
}
