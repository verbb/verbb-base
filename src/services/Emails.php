<?php
namespace verbb\base\services;

use verbb\base\helpers\EmailHtml;

use Craft;
use craft\base\Component;
use craft\enums\CmsEdition;
use craft\events\TemplateEvent;
use craft\helpers\App;
use craft\helpers\Template;
use craft\helpers\UrlHelper;
use craft\mail\Message;
use craft\web\View;

use yii\mail\MailEvent;

use Throwable;
use WeakReference;

use Twig\Markup;

/**
 * The shared look for emails Verbb plugins send.
 *
 * Plugins opt in. A plugin using Craft's system messages registers their keys, and one with its own HTML calls `render()`.
 */
class Emails extends Component
{
    // Constants
    // =========================================================================

    public const LAYOUT_TEMPLATE = 'verbb-base/_email/layout';

    /** A site's own template for every Verbb email. `<this>/<plugin-handle>` is for a single plugin, and wins over it. */
    public const SITE_TEMPLATE = '_verbb/email';

    private const CRAFT_TEMPLATES = ['_special/email', '_special/email.html', '_special/email.twig'];
    private const DEFAULT_LOGO_WIDTH = 160;
    private const DEFAULT_PAGE_COLOR = '#f1f5f9';
    private const DEFAULT_CARD_RADIUS = 8;


    // Properties
    // =========================================================================

    private array $_messages = [];
    private ?WeakReference $_message = null;
    private bool $_rendering = false;


    // Public Methods
    // =========================================================================

    /**
     * Opt a plugin's system messages into the shared look, by their keys. The handler that registers the messages with
     * Craft is early enough.
     */
    public function registerMessages(string $pluginHandle, array $keys): void
    {
        foreach ($keys as $key) {
            $this->_messages[$key] = $pluginHandle;
        }
    }

    /**
     * Wrap a plugin's own HTML, for emails that don't use system messages. Call it with the email's site and language current.
     *
     * Every variable is passed to a site's own template. These also set parts of the layout: `heading`, `preheader`,
     * `footer`, `brandName`, `logoUrl` and `logoWidth`. Text is escaped unless it's passed as `Markup`.
     *
     * A plugin with its own branding settings can set `pageColor`, a hex color, and `cardRadius`, in pixels. With
     * `logoMaxHeight`, in pixels, a logo keeps its own size up to that height and `logoWidth`.
     */
    public function render(string $pluginHandle, string|Markup $body, array $variables = []): string
    {
        $options = array_intersect_key($variables, array_flip(['heading', 'preheader', 'footer', 'brandName', 'logoUrl', 'logoWidth', 'logoMaxHeight', 'pageColor', 'cardRadius']));
        $variables = $this->_getVariables((string)$body, $options, $variables);

        if (($output = $this->_renderSiteTemplate($pluginHandle, $variables)) !== null) {
            return $output;
        }

        // The same choice Craft makes for a system message.
        $template = App::parseEnv($this->_getCraftTemplate());

        if ($template) {
            try {
                return $this->_renderTemplate($template, $variables, View::TEMPLATE_MODE_SITE);
            } catch (Throwable $e) {
                $this->_logError($template, $e);
            }
        }

        return $this->_renderTemplate(self::LAYOUT_TEMPLATE, $variables, View::TEMPLATE_MODE_CP);
    }

    /**
     * Craft doesn't pass the subject to the email template, so hold the message until its HTML has been rendered.
     */
    public function handleBeforePrep(MailEvent $event): void
    {
        // A plugin may not have registered its keys yet, so they're checked later. A weak reference lets a queue worker
        // free the message and its attachments once it's sent.
        $this->_message = $event->message instanceof Message ? WeakReference::create($event->message) : null;
    }

    /**
     * Replace what Craft rendered for a registered system message. Working from the finished body means its wording is
     * only rendered once, and anything that previews a message through Craft's template gets the same result.
     */
    public function handleAfterRenderTemplate(TemplateEvent $event): void
    {
        // This runs for every template on the site, so leave as early as possible.
        if (!$this->_messages || $this->_rendering) {
            return;
        }

        $key = $event->variables['emailKey'] ?? null;
        $body = $event->variables['body'] ?? null;

        if (!is_string($key) || !isset($this->_messages[$key]) || (!is_string($body) && !$body instanceof Markup)) {
            return;
        }

        $isCraftTemplate = $event->templateMode === View::TEMPLATE_MODE_CP && in_array($event->template, self::CRAFT_TEMPLATES, true);

        if (!$isCraftTemplate && $event->template !== App::parseEnv($this->_getCraftTemplate())) {
            return;
        }

        $message = $this->_message?->get();

        // A preview has no message, so it can pass the subject as `emailSubject`.
        $subject = $message?->key === $key ? $message->getSubject() : ($event->variables['emailSubject'] ?? null);
        // The wording's own heading takes over from the subject.
        $heading = $subject !== null && !EmailHtml::startsWithHeading((string)$body) ? EmailHtml::plainText((string)$subject) : null;
        $variables = $this->_getVariables((string)$body, ['heading' => $heading], $event->variables);
        $output = $this->_renderSiteTemplate($this->_messages[$key], $variables);

        // A site that pasted a whole HTML document into the message already has its own design.
        if ($output === null && $isCraftTemplate && !EmailHtml::isDocument((string)$body)) {
            try {
                $output = $this->_renderTemplate(self::LAYOUT_TEMPLATE, $variables, View::TEMPLATE_MODE_CP);
            } catch (Throwable $e) {
                $this->_logError(self::LAYOUT_TEMPLATE, $e);
            }
        }

        $event->output = $output ?? $event->output;
    }


    // Private Methods
    // =========================================================================

    /**
     * `body` stays as the plugin or site wrote it, for templates with their own styles. The layout uses `emailLayout`,
     * which is one variable so it can't clash with a message's own.
     */
    private function _getVariables(string $body, array $options, array $variables): array
    {
        $site = Craft::$app->getSites()->getCurrentSite();
        $language = $variables['language'] ?? Craft::$app->language;

        return [
            'body' => Template::raw($body),
            'language' => $language,
            'emailLayout' => [
                'body' => Template::raw(EmailHtml::style($body)),
                'heading' => $options['heading'] ?? null,
                'preheader' => $options['preheader'] ?? EmailHtml::excerpt($body),
                'footer' => $options['footer'] ?? null,
                'brandName' => $options['brandName'] ?? $site->getName(),
                'logoUrl' => $options['logoUrl'] ?? $this->_getLogoUrl($site->handle),
                'logoWidth' => (int)($options['logoWidth'] ?? $this->_getConfig()['emailLogoWidth'] ?? self::DEFAULT_LOGO_WIDTH),
                'logoMaxHeight' => (int)($options['logoMaxHeight'] ?? 0),
                'pageColor' => $options['pageColor'] ?? self::DEFAULT_PAGE_COLOR,
                'cardRadius' => (int)($options['cardRadius'] ?? self::DEFAULT_CARD_RADIUS),
                'direction' => Craft::$app->getI18n()->getLocaleById($language)->getOrientation(),
            ],
        ] + $variables;
    }

    /**
     * Null means the site has no template of its own, or it failed and the email should still go out.
     */
    private function _renderSiteTemplate(string $pluginHandle, array $variables): ?string
    {
        foreach ([self::SITE_TEMPLATE . '/' . $pluginHandle, self::SITE_TEMPLATE] as $template) {
            if (!Craft::$app->getView()->doesTemplateExist($template, View::TEMPLATE_MODE_SITE)) {
                continue;
            }

            try {
                return $this->_renderTemplate($template, $variables, View::TEMPLATE_MODE_SITE);
            } catch (Throwable $e) {
                $this->_logError($template, $e);

                return null;
            }
        }

        return null;
    }

    private function _renderTemplate(string $template, array $variables, string $templateMode): string
    {
        // A site can use the same file as Craft's email template, which would bring this render back to the event handler.
        $rendering = $this->_rendering;
        $this->_rendering = true;

        try {
            return Craft::$app->getView()->renderTemplate($template, $variables, $templateMode);
        } finally {
            $this->_rendering = $rendering;
        }
    }

    /**
     * The HTML Email Template from Craft's email settings, which Craft only uses on Pro and above.
     */
    private function _getCraftTemplate(): ?string
    {
        if (Craft::$app->edition->value < CmsEdition::Pro->value) {
            return null;
        }

        $mailer = Craft::$app->getMailer();
        // Craft 5.6 added per-site email settings. While it's sending, the mailer's own template already has them applied.
        $overrides = $mailer->siteOverrides ?? [];

        return $overrides[Craft::$app->getSites()->getCurrentSite()->uid]['template'] ?? $mailer->template;
    }

    private function _getConfig(): array
    {
        $config = Craft::$app->getConfig()->getConfigFromFile('verbb-base');

        return is_array($config) ? $config : [];
    }

    private function _getLogoUrl(string $siteHandle): ?string
    {
        $logo = $this->_getConfig()['emailLogo'] ?? null;

        if (is_array($logo)) {
            $logo = $logo[$siteHandle] ?? null;
        }

        $url = is_string($logo) ? App::parseEnv($logo) : null;

        // An environment variable that isn't set comes back as it was written.
        if (!$url || str_starts_with($url, '$')) {
            return null;
        }

        // Email clients need the full address. A path from the domain's root skips any folder the site's own URL has.
        if (UrlHelper::isProtocolRelativeUrl($url)) {
            $url = 'https:' . $url;
        } elseif (UrlHelper::isRootRelativeUrl($url)) {
            $url = UrlHelper::hostInfo(UrlHelper::siteUrl()) . $url;
        } elseif (!UrlHelper::isAbsoluteUrl($url)) {
            $url = UrlHelper::siteUrl($url);
        }

        return preg_match('~^https?://~i', $url) ? $url : null;
    }

    private function _logError(string $template, Throwable $e): void
    {
        Craft::error('Couldn’t render the email template “' . $template . '”: ' . $e->getMessage(), __METHOD__);
        Craft::$app->getErrorHandler()->logException($e);
    }
}
