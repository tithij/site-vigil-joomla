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

        // Not Uri::root(): that resolves to the public site root regardless of
        // which app is running, so a request built from it lands on the
        // front-end's com_ajax (a separate login/session realm from
        // /administrator/) — an admin authenticated only in the backend shows
        // up there as a guest and every authorise() check fails. Uri::base()
        // reflects whatever app is currently executing, which for this field
        // (only ever rendered inside /administrator/) is what we want.
        $ajaxUrl = rtrim(Uri::base(), '/') . '/index.php?option=com_ajax&plugin=sitevigil&group=system&format=json';

        if ('' === (string) $token) {
            $connectUrl = self::APP_URL . '/connect?' . http_build_query([
                'return_url'     => $ajaxUrl . '&sv_action=callback&format=raw',
                'site_url'       => rtrim(Uri::root(), '/') . '/',
                'plugin'         => 'joomla',
                'plugin_version' => defined('SITE_VIGIL_JOOMLA_VERSION') ? SITE_VIGIL_JOOMLA_VERSION : '',
            ]);

            return '
                <div class="card svc-card" id="site-vigil-connector"><div class="card-body">
                <p class="text-muted mb-3">Connect this site to your Site Vigil dashboard to see live status here.</p>
                <p class="mb-3"><a class="btn btn-primary btn-lg" href="' . htmlspecialchars($connectUrl, ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer">Connect automatically</a></p>
                <details class="svc-manual">
                    <summary>Already have a pairing code?</summary>
                    <div class="input-group mt-2" style="max-width:360px;">
                        <input type="text" id="sv_pairing_code" class="form-control" placeholder="e.g. 8F3K-QZ2P" />
                        <button type="button" class="btn btn-secondary" onclick="siteVigilConnectManual()">Connect with code</button>
                    </div>
                    <div id="sv_connect_error" class="alert alert-danger mt-2" style="display:none;"></div>
                </details>
                </div></div>
                ' . $this->styles() . $this->script($ajaxUrl);
        }

        // Connected — fetch (or reuse cached) summary synchronously during render.
        $summary = $this->fetchSummary($token, $summaryJson, $cachedAt);

        // v1 fallback per spec §4 — no SSO magic-link precedent exists
        // anywhere in the dashboard yet, so this defers to a plain login redirect.
        $deepLink = self::APP_URL . '/login?redirect=' . rawurlencode('/site/' . $websiteId);

        return '<div class="card svc-card" id="site-vigil-connector"><div class="card-body">'
            . $this->renderWidget($summary) . '
            <p class="d-flex flex-wrap align-items-center mt-3" style="gap:8px;" id="svc-actions">
                <a class="btn btn-primary" href="' . htmlspecialchars($deepLink, ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer">View full details →</a>
                <button type="button" class="btn btn-secondary" onclick="siteVigilAction(\'refresh\')">Refresh</button>
                <button type="button" class="btn btn-secondary" onclick="siteVigilAction(\'regenerate\')">Regenerate</button>
                <button type="button" class="btn btn-link text-danger ms-auto" onclick="svcShowDisconnectConfirm()">Disconnect</button>
            </p>
            <div class="svc-confirm mt-3" id="svc-confirm" style="display:none;">
                <p class="mb-2">Disconnect this site from Site Vigil? It will stop reporting status here until reconnected with a new pairing code.</p>
                <div class="d-flex" style="gap:8px;">
                    <button type="button" class="btn btn-secondary" onclick="svcHideDisconnectConfirm()">Cancel</button>
                    <button type="button" class="btn btn-danger" onclick="siteVigilAction(\'disconnect\')">Disconnect</button>
                </div>
            </div>
            </div></div>
            ' . $this->styles() . $this->script($ajaxUrl);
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
            return '<div class="alert alert-warning mb-0">Disconnected from Site Vigil — <a href="javascript:location.reload()">reload the page</a> to reconnect.</div>';
        }
        if (!empty($summary['error'])) {
            return '<div class="alert alert-danger mb-0">' . htmlspecialchars($summary['error'], ENT_QUOTES) . '</div>';
        }

        $colors = ['ONLINE' => '#10b981', 'DEGRADED' => '#f59e0b', 'OFFLINE' => '#f43f5e'];
        $status = $summary['status'] ?? 'UNKNOWN';
        $label  = ucfirst(strtolower($status));
        $color  = $colors[$status] ?? '#8c8f94';
        $incident = $summary['last_incident'] ?? null;

        $incidentHtml = $incident
            ? htmlspecialchars($incident['type'], ENT_QUOTES) . ' — ' . (int) $incident['duration_minutes'] . ' min'
            : 'None in the last 30 days';

        $updatedHtml = !empty($summary['generated_at'])
            ? '<span class="svc-updated">Updated ' . htmlspecialchars($this->timeAgo($summary['generated_at']), ENT_QUOTES) . ' ago</span>'
            : '';

        $stats = [
            ['Uptime (30d)', htmlspecialchars((string) ($summary['uptime_pct_30d'] ?? '—'), ENT_QUOTES) . '%'],
            ['SSL expires in', isset($summary['ssl_days_remaining']) && $summary['ssl_days_remaining'] !== null ? (int) $summary['ssl_days_remaining'] . ' days' : '—'],
            ['Domain expires in', isset($summary['domain_days_remaining']) && $summary['domain_days_remaining'] !== null ? (int) $summary['domain_days_remaining'] . ' days' : '—'],
            ['Sessions today', (int) ($summary['sessions_today'] ?? 0)],
            ['Active now', (int) ($summary['active_now'] ?? 0)],
        ];

        $statsHtml = '';
        foreach ($stats as $stat) {
            $statsHtml .= '<div class="col-6 col-md-4"><div class="svc-stat"><span class="svc-stat-label">' . htmlspecialchars($stat[0], ENT_QUOTES) . '</span><span class="svc-stat-value">' . $stat[1] . '</span></div></div>';
        }
        $statsHtml .= '<div class="col-12"><div class="svc-stat"><span class="svc-stat-label">Last incident</span><span class="svc-stat-value svc-stat-value--small">' . $incidentHtml . '</span></div></div>';

        return '
            <div class="d-flex flex-wrap align-items-center justify-content-between mb-3" style="gap:8px;">
                <span class="svc-badge" style="color:' . $color . ';background:' . $color . '1a;"><span class="svc-dot" style="background:' . $color . ';"></span>' . htmlspecialchars($label, ENT_QUOTES) . '</span>
                ' . $updatedHtml . '
            </div>
            <div class="row g-2">' . $statsHtml . '</div>';
    }

    /** Coarse relative-time string — no Joomla equivalent of WP's human_time_diff(). */
    private function timeAgo($isoString)
    {
        $diff = max(0, time() - strtotime($isoString));
        if ($diff < 60) {
            return $diff . 's';
        }
        if ($diff < 3600) {
            return floor($diff / 60) . 'm';
        }
        if ($diff < 86400) {
            return floor($diff / 3600) . 'h';
        }
        return floor($diff / 86400) . 'd';
    }

    private function styles()
    {
        return '<style>
            #site-vigil-connector.svc-card { max-width: 640px; }
            #site-vigil-connector .svc-manual { margin-top: 4px; }
            #site-vigil-connector .svc-manual summary { cursor: pointer; font-weight: 600; }
            #site-vigil-connector .svc-badge { display: inline-flex; align-items: center; gap: 7px; font: 600 12px/1 -apple-system, sans-serif; letter-spacing: .04em; text-transform: uppercase; padding: 6px 12px; border-radius: 999px; }
            #site-vigil-connector .svc-dot { width: 7px; height: 7px; border-radius: 50%; display: inline-block; flex-shrink: 0; }
            #site-vigil-connector .svc-updated { font-size: 12px; opacity: .65; }
            #site-vigil-connector .svc-stat { background: rgba(127,127,127,.08); border: 1px solid rgba(127,127,127,.2); border-radius: 6px; padding: 8px 12px; height: 100%; }
            #site-vigil-connector .svc-stat-label { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .03em; opacity: .65; margin-bottom: 4px; }
            #site-vigil-connector .svc-stat-value { display: block; font-size: 15px; font-weight: 600; }
            #site-vigil-connector .svc-stat-value--small { font-size: 13px; font-weight: 500; }
            #site-vigil-connector .svc-confirm { padding: 12px 14px; border: 1px solid #dc3545; background: rgba(220,53,69,.08); border-radius: 6px; }
            #site-vigil-connector .svc-confirm p { margin: 0; font-size: 13px; }
        </style>';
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
            var errEl = document.getElementById("sv_connect_error");
            errEl.style.display = "none";
            fetch(' . $ajaxUrlJs . ' + "&sv_action=manual", {
                method: "POST",
                headers: { "Content-Type": "application/x-www-form-urlencoded" },
                body: "code=" + encodeURIComponent(code),
            }).then(function (r) {
                return r.text().then(function (text) {
                    var data = null;
                    try { data = JSON.parse(text); } catch (e) { /* not JSON — likely a PHP notice or session redirect ahead of it */ }
                    if (!data) {
                        throw new Error("Unexpected response from the server (HTTP " + r.status + "). Check that you are still logged in as an administrator.");
                    }
                    return data;
                });
            }).then(function (res) {
                // res.error is our own response shape. res.success === false is
                // the com_ajax envelope used for anything that reaches it as a
                // thrown exception instead — checked too so a failure never
                // silently falls through to the "it worked" reload below.
                if (res && (res.error || res.success === false)) {
                    errEl.style.display = "block";
                    errEl.textContent = res.error || res.message || "Something went wrong — please try again.";
                    return;
                }
                window.location.reload();
            }).catch(function (err) {
                errEl.style.display = "block";
                errEl.textContent = err.message || "Something went wrong — please try again.";
            });
        }
        function siteVigilAction(action) {
            fetch(' . $ajaxUrlJs . ' + "&sv_action=" + action, { method: "POST" })
                .then(function () { window.location.reload(); })
                .catch(function () { window.location.reload(); });
        }
        function svcShowDisconnectConfirm() {
            document.getElementById("svc-actions").style.display = "none";
            document.getElementById("svc-confirm").style.display = "block";
        }
        function svcHideDisconnectConfirm() {
            document.getElementById("svc-confirm").style.display = "none";
            document.getElementById("svc-actions").style.display = "flex";
        }
        </script>';
    }
}
