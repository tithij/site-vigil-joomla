<?php
/**
 * @package     SiteVigil.Plugin
 * @subpackage  System.SiteVigil
 *
 * @copyright   Copyright (C) 2026 Site Vigil. All rights reserved.
 * @license     GNU General Public License version 2
 * @link        https://site-vigil.com
 */

defined('_JEXEC') or die;

use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Plugin\CMSPlugin;

/**
 * Site Vigil system plugin.
 *
 * Injects the Site Vigil visitor-tracking snippet into every front-end page.
 * Configure the Tracking ID in Plugins → System → Site Vigil.
 */
class PlgSystemSitevigil extends CMSPlugin
{
    protected $autoloadLanguage = true;

    /**
     * Fires just before Joomla compiles the document <head>.
     * We use this event so the tracking script lands in <head> on every page.
     */
    public function onBeforeCompileHead(): void
    {
        $app = $this->getApplication();

        // Only inject on the public-facing site, not the administrator.
        if ($app->isClient('administrator')) {
            return;
        }

        // Only inject into HTML responses (not JSON API calls, etc.).
        if (!($app->getDocument() instanceof HtmlDocument)) {
            return;
        }

        $trackingId = trim((string) $this->params->get('tracking_id', ''));

        if ($trackingId === '') {
            return;
        }

        // These values intentionally match the site-vigil-visitors npm package (core.ts)
        // and the WordPress plugin so all integrations behave identically.
        $endpoint   = 'https://visit-tracker.tithij.workers.dev';
        $sessionKey = 'tithij_session';

        $encodedId       = json_encode($trackingId,  JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $encodedEndpoint = json_encode($endpoint,    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $encodedSession  = json_encode($sessionKey,  JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $script = <<<JS
(function () {
  var siteId     = {$encodedId};
  var endpoint   = {$encodedEndpoint};
  var sessionKey = {$encodedSession};

  function getSessionId() {
    var id = sessionStorage.getItem(sessionKey);
    if (!id) {
      id = (crypto.randomUUID ? crypto.randomUUID() : 'session-' + Math.random().toString(36).slice(2) + '-' + Date.now());
      sessionStorage.setItem(sessionKey, id);
    }
    return id;
  }

  function send(action) {
    fetch(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        siteId:    siteId,
        timestamp: new Date().toISOString(),
        page:      window.location.pathname,
        referrer:  document.referrer,
        action:    action,
        sessionId: getSessionId(),
      }),
      keepalive: true,
    }).catch(function () {});
  }

  send('visit');
  window.addEventListener('beforeunload', function () { send('leave'); });
})();
JS;

        $app->getDocument()->addCustomTag(
            '<script type="module">' . "\n" . $script . "\n</script>"
        );
    }
}
