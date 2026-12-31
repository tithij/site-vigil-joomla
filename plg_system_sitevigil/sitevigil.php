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
use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

// Read by fields/connector.php when building the "Connect automatically" URL.
if (!defined('SITE_VIGIL_JOOMLA_VERSION')) {
    define('SITE_VIGIL_JOOMLA_VERSION', '0.5.1');
}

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
        // Not $this->getApplication(): this plugin ships as a flat legacy-style
        // file (no services/provider.php), so Joomla's DI container never calls
        // setApplication() on it and that would be null on every page load.
        $app = Factory::getApplication();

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
        $endpoint   = 'https://t.site-vigil.com';
        $sessionKey = 'tithij_session';

        // JSON_HEX_TAG so a tracking ID containing </script> can't close the tag.
        $encodedId       = json_encode($trackingId,  JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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

    const API_BASE = 'https://phypjtigarnygtfvsseh.supabase.co/functions/v1';

    /**
     * com_ajax entry point (index.php?option=com_ajax&plugin=sitevigil&group=system)
     * for the CMS Plugin Connector v2 — the connect handshake (redirect
     * callback + manual pairing code) and disconnect/refresh, called from
     * fields/connector.php's inline JS (or, for the redirect
     * flow, from the dashboard's /connect page directly navigating here).
     */
    public function onAjaxSitevigil()
    {
        $app = Factory::getApplication();
        $input = $app->getInput();
        $action = $input->getCmd('sv_action', '');

        // Require both, as Joomla's own plugin edit screen does: core.manage to
        // reach com_plugins, core.edit to change a plugin. core.edit alone is not
        // enough — Managers and front-end Editors inherit it from the global
        // permissions without having any access to plugins.
        $identity   = $app->getIdentity();
        $authorised = $identity && !$identity->guest && (
            $identity->authorise('core.manage', 'com_plugins')
            && $identity->authorise('core.edit', 'com_plugins')
        );

        if ('callback' === $action) {
            // Full-page redirect flow (the browser navigates here directly from
            // the dashboard) — let Joomla's own exception handling produce the
            // "Forbidden" page here, since there's no fetch()/JSON consumer on
            // this leg to silently swallow it.
            if (!$authorised) {
                throw new \Exception('Forbidden', 403);
            }

            // CSRF/account-linking guard — see renderConnectHero()'s comment
            // in fields/connector.php for why this leg needs it. Read-once:
            // clear the session value regardless of outcome so a state can't
            // be replayed.
            $session = $app->getSession();
            $expectedState = $session->get('sitevigil.connect_state');
            $session->set('sitevigil.connect_state', null);
            $state = $input->getString('state', '');

            if ('' === $state || empty($expectedState) || !hash_equals((string) $expectedState, $state)) {
                $app->enqueueMessage('Connect request expired or could not be verified — click "Connect automatically" again.', 'error');
                $app->redirect($this->pluginEditUrl());
                return;
            }

            $code = $input->getString('code', '');
            $result = $this->exchangeCode($code);
            $app->enqueueMessage(
                isset($result['error']) ? $result['error'] : 'Site Vigil connected.',
                isset($result['error']) ? 'error' : 'message'
            );
            $app->redirect($this->pluginEditUrl());
            return;
        }

        // Every other action is driven by fields/connector.php's fetch() calls,
        // which only ever check res.error. Throwing here would instead hit
        // com_ajax's own {success:false, message:...} envelope — a shape our
        // client never checks — so a plain 403 would look like a no-op success
        // (a reload with nothing actually changed) rather than a visible error.
        if (!$authorised) {
            $this->sendJson(['error' => 'Forbidden — your account does not have permission to manage plugins.']);
        }

        // sv_action is read via getCmd() above, which (like the rest of Joomla's
        // Input class when no sub-property is named) resolves against $_REQUEST —
        // so without this check these three state-changing actions would also
        // fire on a plain GET, making them triggerable via a bare link or <img>
        // tag from any authenticated admin's browser (CSRF). The "callback" leg
        // above is intentionally exempt: it's the target of a real browser
        // redirect from the dashboard and has to remain GET-reachable (it checks
        // its own one-time state instead). POST alone isn't enough either, since
        // another site can submit a form, so these also need Joomla's form token,
        // which fields/connector.php sends with every fetch().
        if (in_array($action, ['manual', 'disconnect', 'refresh'], true)) {
            if ('POST' !== strtoupper($input->getMethod())) {
                $this->sendJson(['error' => 'Invalid request method.']);
            }
            if (!Session::checkToken('post')) {
                $this->sendJson(['error' => 'Your session has expired. Reload this page and try again.']);
            }
        }

        if ('manual' === $action) {
            $code = $input->post->getString('code', '');
            $this->sendJson($this->exchangeCode($code));
        }

        if ('disconnect' === $action) {
            // Clears the tracking ID, which stops visitor tracking, and forgets
            // the local token. Same as the WordPress plugin's
            // handle_disconnect() — the field then falls back to the connect
            // hero, which already offers "Connect automatically" / a pairing
            // code, so there's no separate in-place "regenerate" concept here.
            $this->persistParams(['tracking_id' => '', 'plugin_token' => '', 'website_id' => '', 'summary_cache' => '', 'summary_cached_at' => 0]);
            $this->sendJson(['ok' => true]);
        }

        if ('refresh' === $action) {
            $this->persistParams(['summary_cache' => '', 'summary_cached_at' => 0]);
            $this->sendJson(['ok' => true]);
        }
    }

    /**
     * Discards any buffered output before echoing — a Joomla core deprecation
     * notice or stray warning ahead of our own output (common on PHP 8.1+)
     * otherwise corrupts the JSON body and fields/connector.php's fetch()
     * calls fail silently on the parse error.
     */
    private function sendJson(array $data)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json');
        echo json_encode($data);
        Factory::getApplication()->close();
    }

    private function pluginEditUrl()
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select('extension_id')
            ->from('#__extensions')
            ->where($db->quoteName('element') . ' = ' . $db->quote('sitevigil'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'));
        $db->setQuery($query);
        $extensionId = (int) $db->loadResult();

        return Uri::root() . 'administrator/index.php?option=com_plugins&task=plugin.edit&extension_id=' . $extensionId;
    }

    private function exchangeCode($code)
    {
        $code = trim((string) $code);
        if ('' === $code) {
            return ['error' => 'No pairing code was provided.'];
        }

        try {
            $http = HttpFactory::getHttp();
            $response = $http->post(
                self::API_BASE . '/exchange-connect-code',
                json_encode(['code' => $code]),
                ['Content-Type' => 'application/json'],
                15
            );
        } catch (\Exception $e) {
            return ['error' => 'Could not reach Site Vigil: ' . $e->getMessage()];
        }

        $body = json_decode((string) $response->body, true);

        if (200 !== $response->code || empty($body['plugin_token'])) {
            return ['error' => $body['error'] ?? 'Connection code expired or invalid — generate a new one and try again.'];
        }

        $changes = [
            'plugin_token'      => $body['plugin_token'],
            'website_id'        => $body['website_id'],
            'summary_cache'     => '',
            'summary_cached_at' => 0,
        ];
        // Bundled response (matches the WordPress plugin's exchange_and_store()) —
        // the only place tracking_id gets set from the connect handshake; there's
        // no separate UI field for it, so nothing here can conflict with a
        // manually typed value in the Tracking ID field above the connector.
        if (!empty($body['tracking_id'])) {
            $changes['tracking_id'] = (string) $body['tracking_id'];
        }
        $this->persistParams($changes);

        return ['ok' => true];
    }

    /** Same #__extensions params merge used by fields/connector.php — kept here too since exchangeCode() needs it independent of field rendering. */
    private function persistParams(array $changes)
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select(['extension_id', 'params'])
            ->from('#__extensions')
            ->where($db->quoteName('element') . ' = ' . $db->quote('sitevigil'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'));
        $db->setQuery($query);
        $row = $db->loadObject();
        if (!$row) {
            return;
        }

        $params = json_decode($row->params ?: '{}', true) ?: [];
        foreach ($changes as $key => $value) {
            $params[$key] = $value;
        }

        $update = $db->getQuery(true)
            ->update('#__extensions')
            ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($params)))
            ->where($db->quoteName('extension_id') . ' = ' . (int) $row->extension_id);
        $db->setQuery($update)->execute();
    }
}
