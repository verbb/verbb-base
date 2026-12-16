<?php
namespace verbb\base\helpers;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\helpers\Html;
use craft\i18n\Locale;

use DateTime;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/**
 * Formats dates for the control panel the way Craft does, in the user's formatting locale and time zone.
 *
 * - `full()` is for sidebars, details panes and hover titles: “12/14/2026, 4:30 PM AEDT”.
 * - `list()` is for element indexes and tables, matching Craft's date columns: “4:30 PM”, “Yesterday”, “Thursday”,
 *   then the short date.
 * - `elapsed()` is for activity feeds, notes, queues and “last checked” lines: “24 minutes ago”, “Yesterday”,
 *   “4 days ago”, then the short date.
 * - `day()` is for dates where the time means nothing.
 *
 * Each accepts a date, a Unix timestamp or a database string. A string with no time zone is read as UTC, as Craft
 * stores dates, and every value moves to Craft's time zone before formatting, so a weekday is never named in UTC.
 */
class Dates
{
    // Static Methods
    // =========================================================================

    /**
     * Returns the value as a date in Craft's time zone, or null when it's empty or not a date.
     */
    public static function toDateTime(mixed $value): ?DateTime
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }

        $timeZone = new DateTimeZone(Craft::$app->getTimeZone());

        try {
            if ($value instanceof DateTimeInterface) {
                $date = DateTime::createFromInterface($value);
            } elseif (is_int($value) || (is_string($value) && ctype_digit($value))) {
                $date = new DateTime('@' . $value);
            } elseif (is_string($value)) {
                // A zone or offset in the string wins over this one.
                $date = new DateTime($value, new DateTimeZone('UTC'));
            } else {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        return $date->setTimezone($timeZone);
    }

    /**
     * Craft's short date and time with the time zone, as its element sidebars and revision menus show them.
     */
    public static function full(mixed $value): string
    {
        $date = self::toDateTime($value);

        return $date ? Craft::$app->getFormatter()->asDatetime($date, Locale::LENGTH_SHORT, true) : '';
    }

    /**
     * The time for today, “Yesterday”, the weekday within a week, then the short date, as Craft's element index
     * columns show dates. A future date beyond today shows its short date.
     */
    public static function list(mixed $value): string
    {
        $date = self::toDateTime($value);

        return $date ? Craft::$app->getFormatter()->asTimestamp($date, Locale::LENGTH_SHORT) : '';
    }

    /**
     * How long ago, in the interface language: “Just now”, “24 minutes ago”, “3 hours ago”, “Yesterday”,
     * “4 days ago”, then the short date after a week. A future date shows as `list()` does.
     */
    public static function elapsed(mixed $value): string
    {
        $date = self::toDateTime($value);

        if (!$date) {
            return '';
        }

        $now = DateTimeHelper::now();
        $seconds = $now->getTimestamp() - $date->getTimestamp();

        if ($seconds < 0) {
            return self::list($date);
        }

        $minutes = intdiv($seconds, 60);
        $days = self::_calendarDaysBetween($date, $now);

        // These strings are shared with Plugin Kit's browser formatting, so a site translates them once.
        $t = fn(string $message, array $params = []) => Craft::t(PluginKit::TRANSLATION_CATEGORY, $message, $params);

        return match (true) {
            $minutes < 1 => $t('Just now'),
            $minutes === 1 => $t('1 minute ago'),
            $minutes < 60 => $t('{count} minutes ago', ['count' => $minutes]),
            $days === 0 && $minutes < 120 => $t('1 hour ago'),
            $days === 0 => $t('{count} hours ago', ['count' => intdiv($minutes, 60)]),
            $days === 1 => $t('Yesterday'),
            $days < 7 => $t('{count} days ago', ['count' => $days]),
            default => Craft::$app->getFormatter()->asDate($date, Locale::LENGTH_SHORT),
        };
    }

    /**
     * The date alone. Use the short length in tables and sidebars, and medium inside a sentence.
     */
    public static function day(mixed $value, string $length = Locale::LENGTH_SHORT): string
    {
        $date = self::toDateTime($value);

        return $date ? Craft::$app->getFormatter()->asDate($date, $length) : '';
    }

    /**
     * The ISO 8601 value for a `datetime` attribute.
     */
    public static function iso(mixed $value): string
    {
        return self::toDateTime($value)?->format(DateTimeInterface::ATOM) ?? '';
    }

    /**
     * A `<time>` element in one of the styles above, with its ISO value and, unless it's already the full date, the
     * full date as its title.
     *
     * @param string $style `list`, `elapsed`, `full` or `day`.
     */
    public static function html(mixed $value, string $style = 'list'): string
    {
        $date = self::toDateTime($value);

        if (!$date) {
            return '';
        }

        $text = match ($style) {
            'elapsed' => self::elapsed($date),
            'full' => self::full($date),
            'day' => self::day($date),
            default => self::list($date),
        };

        return Html::tag('time', Html::encode($text), [
            'datetime' => self::iso($date),
            'title' => $style === 'full' ? false : self::full($date),
        ]);
    }


    // Private Methods
    // =========================================================================

    private static function _calendarDaysBetween(DateTime $date, DateTime $now): int
    {
        $from = (clone $date)->setTime(0, 0);
        $to = (clone $now)->setTimezone($date->getTimezone())->setTime(0, 0);

        // Rounded because a day with a daylight saving change isn't 24 hours long.
        return (int)round(($to->getTimestamp() - $from->getTimestamp()) / 86400);
    }
}
