<?php
namespace verbb\base;

use verbb\base\base\Module;
use verbb\base\helpers\PluginKit;
use verbb\base\services\Emails;
use verbb\base\web\twig\Extension;

use Craft;
use craft\events\RegisterTemplateRootsEvent;
use craft\events\TemplateEvent;
use craft\mail\Mailer;
use craft\web\View;

use yii\base\Event;
use yii\mail\MailEvent;

class Base extends Module
{
    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        $this->setComponents([
            'emails' => Emails::class,
        ]);

        $this->_registerTwigExtensions();
        $this->_registerEmailEvents();

        // Plugin Kit's shared strings, so every Verbb plugin on a page uses the same translations.
        PluginKit::registerTranslationSource();
    }

    public function getEmails(): Emails
    {
        return $this->get('emails');
    }


    // Private Methods
    // =========================================================================

    private function _registerTwigExtensions(): void
    {
        Craft::$app->getView()->registerTwigExtension(new Extension());
    }

    private function _registerEmailEvents(): void
    {
        // Lets a site's own email template extend the shared one. The folder's underscore keeps it from having a public URL.
        Event::on(View::class, View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS, function(RegisterTemplateRootsEvent $event) {
            $event->roots['verbb-base/_email'] = $this->getBasePath() . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . '_email';
        });

        Event::on(Mailer::class, Mailer::EVENT_BEFORE_PREP, fn(MailEvent $event) => $this->getEmails()->handleBeforePrep($event));
        Event::on(View::class, View::EVENT_AFTER_RENDER_TEMPLATE, fn(TemplateEvent $event) => $this->getEmails()->handleAfterRenderTemplate($event));
    }
}
