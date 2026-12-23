<?php
namespace verbb\base\web\twig;

use verbb\base\helpers\Avatar;
use verbb\base\helpers\Dates;

use craft\elements\User;
use craft\helpers\ArrayHelper;

use InvalidArgumentException;

use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFunction;

class Extension extends AbstractExtension
{
    // Public Methods
    // =========================================================================

    public function getName(): string
    {
        return 'Verbb Twig Extensions';
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('vuiGetValue', [$this, 'getValue']),
            new TwigFunction('displayName', [$this, 'displayName']),
            new TwigFunction('vuiUnsupportedFieldType', [$this, 'unsupportedFieldType']),
            new TwigFunction('verbbDate', [$this, 'date']),
            new TwigFunction('verbbAvatar', [$this, 'avatar']),
        ];
    }

    public function unsupportedFieldType(string $type): void
    {
        throw new InvalidArgumentException(sprintf('Unsupported proxyField type "%s".', $type));
    }

    /**
     * A `<time>` element for a control panel date, from `Dates::html()`. The style is `list` (the default), `elapsed`,
     * `full` or `day`.
     */
    public function date(mixed $value, string $style = 'list'): Markup
    {
        return new Markup(Dates::html($value, $style), 'UTF-8');
    }

    /**
     * A person's photo or initials, from `Avatar::html()`. The options are `size`, `photo` and `icon`.
     */
    public function avatar(?string $name, User|int|null $account = null, array $options = []): Markup
    {
        return new Markup(Avatar::html($name, $account, $options), 'UTF-8');
    }

    public function getValue(array $array, string $key, mixed $default = null): mixed
    {
        if (is_array($array)) {
            return ArrayHelper::getValue($array, $key, $default);
        }

        return null;
    }

    public function displayName(object|string $value): ?string
    {
        if ((is_string($value) && class_exists($value)) || is_object($value)) {
            if (method_exists($value, 'displayName')) {
                return $value::displayName();
            }

            if (is_object($value)) {
                $value = $value::class;
            }

            $classNameParts = explode('\\', $value);

            return array_pop($classNameParts);
        }

        return '';
    }
}
