<?php
/**
 * @package     SiteVigil.Plugin
 * @subpackage  System.SiteVigil
 *
 * Renders the CMS Plugin Connector v2 UI (connect button, pairing-code
 * input, read-only summary widget, disconnect/regenerate) inside the
 * plugin's params form. Legacy (non-namespaced) field-path field type —
 * matches this plugin's existing flat structure rather than introducing a
 * PSR-4 src/ tree just for this one field.
 *
 * plugin_token / website_id / summary_cache / summary_cached_at are declared
 * as their own hidden fields in sitevigil.xml (not rendered by this field),
 * so a normal "Save" on the plugin's params form (e.g. editing tracking_id)
 * carries them forward instead of Joomla wiping them from params. The AJAX
 * handler (onAjaxSitevigil in sitevigil.php) is what actually persists fresh
 * values immediately after connect/disconnect/refresh, independent of the
 * form's own Save button.
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Uri\Uri;

class JFormFieldConnector extends FormField
{
    protected $type = 'Connector';

    const API_BASE = 'https://phypjtigarnygtfvsseh.supabase.co/functions/v1';
    const APP_URL  = 'https://app.site-vigil.com';
    const SUMMARY_TTL = 300; // seconds

    protected function getInput()
    {
        $params = $this->form->getData()->get('params', new \stdClass());
        $token       = $params->plugin_token ?? '';
        $websiteId   = $params->website_id ?? '';
        $summaryJson = $params->summary_cache ?? '';
        $cachedAt    = (int) ($params->summary_cached_at ?? 0);

        $ajaxUrl = Uri::root() . 'index.php?option=com_ajax&plugin=sitevigil&group=system&format=json';

        if ('' === (string) $token) {
            $connectUrl = self::APP_URL . '/connect?' . http_build_query([
                'return_url'     => $ajaxUrl . '&sv_action=callback&format=raw',
                'site_url'       => rtrim(Uri::root(), '/') . '/',
                'plugin'         => 'joomla',
                'plugin_version' => defined('SITE_VIGIL_JOOMLA_VERSION') ? SITE_VIGIL_JOOMLA_VERSION : '',
            ]);

            return '
                <p>Connect this site to your Site Vigil dashboard to see live status here.</p>
                <p><a class="btn btn-primary" href="' . htmlspecialchars($connectUrl, ENT_QUOTES) . '">Connect automatically</a></p>
                <div class="input-group" style="max-width:360px;">
                    <input type="text" id="sv_pairing_code" class="form-control" placeholder="e.g. 8F3K-QZ2P" />
                    <button type="button" class="btn btn-secondary" onclick="siteVigilConnectManual()">Connect with code</button>
                </div>
                <div id="sv_connect_error" class="alert alert-danger" style="display:none;margin-top:8px;"></div>
                ' . $this->script($ajaxUrl);
        }

        // Connected — fetch (or reuse cached) summary synchronously during render.
        $summary = $this->fetchSummary($token, $summaryJson, $cachedAt);

        // v1 fallback per spec §4 — no SSO magic-link precedent exists
        // anywhere in the dashboard yet, so this defers to a plain login redirect.
        $deepLink = self::APP_URL . '/login?redirect=' . rawurlencode('/site/' . $websiteId);

        return $this->renderWidget($summary) . '
            <p style="margin-top:8px;">
                <a class="btn btn-secondary" href="' . htmlspecialchars($deepLink, ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer">View full details on Site Vigil</a>
                <button type="button" class="btn btn-secondary" onclick="siteVigilAction(\'refresh\')">Refresh</button>
                <button type="button" class="btn btn-secondary" onclick="siteVigilAction(\'regenerate\')">Regenerate</button>
                <button type="button" class="btn btn-danger" onclick="siteVigilAction(\'disconnect\')">Disconnect</button>
            </p>
            ' . $this->script($ajaxUrl);
    }

    private function fetchSummary($token, $cachedJson, $cachedAt)
    {
        if ($cachedJson !== '' && (time() - $cachedAt) < self::SUMMARY_TTL) {
            $decoded = json_decode($cachedJson, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        try {
            $http = HttpFactory::getHttp();
            $response = $http->get(self::API_BASE . '/get-site-summary', ['Authorization' => 'Bearer ' . $token], 15);
        } catch (\Exception $e) {
            return ['error' => 'Could not reach Site Vigil: ' . $e->getMessage()];
        }

        $body = json_decode((string) $response->body, true);

        if (401 === $response->code || 404 === $response->code) {
            $this->persistParams(['plugin_token' => '', 'website_id' => '', 'summary_cache' => '', 'summary_cached_at' => 0]);
            return ['disconnected' => true];
        }
        if (429 === $response->code) {
            $decoded = json_decode($cachedJson, true);
            return is_array($decoded) ? $decoded : ['error' => 'Rate limited — try refreshing again shortly.'];
        }
        if (200 !== $response->code || !is_array($body)) {
            return ['error' => $body['error'] ?? 'Unexpected error fetching summary.'];
        }

        $this->persistParams(['summary_cache' => json_encode($body), 'summary_cached_at' => time()]);
        return $body;
    }

    private function renderWidget($summary)
    {
        if (!empty($summary['disconnected'])) {
            return '<div class="alert alert-warning">Disconnected — reconnect above.</div>';
        }
        if (!empty($summary['error'])) {
            return '<div class="alert alert-danger">' . htmlspecialchars($summary['error'], ENT_QUOTES) . '</div>';
        }

        $colors = ['ONLINE' => '#31b898', 'DEGRADED' => '#e0a800', 'OFFLINE' => '#dc3545'];
        $status = $summary['status'] ?? 'UNKNOWN';
        $color  = $colors[$status] ?? '#71717a';
        $incident = $summary['last_incident'] ?? null;

        $incidentHtml = $incident
            ? htmlspecialchars($incident['type'], ENT_QUOTES) . ' — ' . (int) $incident['duration_minutes'] . ' min'
            : 'None in the last 30 days';

        return '
            <table class="table" style="max-width:520px;">
                <tbody>
                    <tr><td><strong>Status</strong></td><td><span style="color:' . $color . ';font-weight:bold;">' . htmlspecialchars($status, ENT_QUOTES) . '</span></td></tr>
                    <tr><td><strong>Uptime (30d)</strong></td><td>' . htmlspecialchars((string) ($summary['uptime_pct_30d'] ?? '—'), ENT_QUOTES) . '%</td></tr>
                    <tr><td><strong>Last incident</strong></td><td>' . $incidentHtml . '</td></tr>
                    <tr><td><strong>SSL expires in</strong></td><td>' . (isset($summary['ssl_days_remaining']) && $summary['ssl_days_remaining'] !== null ? (int) $summary['ssl_days_remaining'] . ' days' : '—') . '</td></tr>
                    <tr><td><strong>Domain expires in</strong></td><td>' . (isset($summary['domain_days_remaining']) && $summary['domain_days_remaining'] !== null ? (int) $summary['domain_days_remaining'] . ' days' : '—') . '</td></tr>
                    <tr><td><strong>Sessions today</strong></td><td>' . (int) ($summary['sessions_today'] ?? 0) . '</td></tr>
                    <tr><td><strong>Active now</strong></td><td>' . (int) ($summary['active_now'] ?? 0) . '</td></tr>
                </tbody>
            </table>';
    }

    /** Persists directly to this plugin's #__extensions row — same purpose as WP's update_option(). */
    private function persistParams(array $changes)
    {
        $db = Factory::getDbo();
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

    private function script($ajaxUrl)
    {
        $ajaxUrlJs = json_encode($ajaxUrl);
        return '<script>
        function siteVigilConnectManual() {
            var code = document.getElementById("sv_pairing_code").value.trim();
            if (!code) { return; }
            fetch(' . $ajaxUrlJs . ' + "&sv_action=manual", {
                method: "POST",
                headers: { "Content-Type": "application/x-www-form-urlencoded" },
                body: "code=" + encodeURIComponent(code),
            }).then(function (r) { return r.json(); }).then(function (res) {
                if (res && res[0] && res[0].error) {
                    var el = document.getElementById("sv_connect_error");
                    el.style.display = "block";
                    el.textContent = res[0].error;
                    return;
                }
                window.location.reload();
            });
        }
        function siteVigilAction(action) {
            fetch(' . $ajaxUrlJs . ' + "&sv_action=" + action, { method: "POST" })
                .then(function () { window.location.reload(); });
        }
        </script>';
    }
}
