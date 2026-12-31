<?php
/**
 * @package     SiteVigil.Plugin
 * @subpackage  System.SiteVigil
 *
 * @copyright   Copyright (C) 2026 Site Vigil. All rights reserved.
 * @license     GNU General Public License version 2 or later
 *
 * Renders the CMS Plugin Connector v2 UI (connect hero, pairing-code
 * fallback, read-only summary widget, disconnect) inside the plugin's
 * params form. Legacy (non-namespaced) field-path field type — matches
 * this plugin's existing flat structure rather than introducing a PSR-4
 * src/ tree just for this one field.
 *
 * Markup/styling is a deliberate 1:1 port of the WordPress plugin's
 * Site_Vigil_Connector::render_settings_section() (includes/class-connector.php)
 * — same connector-contract mockup (site-vigil-wp-settings-v2.html), same
 * svc-* class names and copy, adapted only where wp-admin's chrome
 * (.button/.notice) has to become Joomla's (.btn/.alert). Keep the two in
 * lockstep when either changes. Not ported: WordPress's separate Dashboard
 * widget — Joomla's admin has no equivalent surface, and duplicating the
 * connect flow there wasn't wanted on the WP side either.
 *
 * plugin_token / website_id / tracking_id / summary_cache / summary_cached_at
 * are declared as their own fields in sitevigil.xml (tracking_id visible,
 * the rest hidden) so a normal "Save" on the plugin's params form carries
 * them forward instead of Joomla wiping them from params. The AJAX handler
 * (onAjaxSitevigil in sitevigil.php) is what actually persists fresh values
 * immediately after connect/disconnect/refresh, independent of the form's
 * own Save button.
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

class JFormFieldConnector extends FormField
{
    protected $type = 'Connector';

    const API_BASE = 'https://phypjtigarnygtfvsseh.supabase.co/functions/v1';
    const APP_URL  = 'https://app.site-vigil.com';
    const TERMS_URL   = 'https://docs.site-vigil.com/terms';
    const PRIVACY_URL = 'https://docs.site-vigil.com/privacy';
    // The backend has no rate limit of its own — this TTL is the only thing
    // controlling call frequency, same reasoning as the WordPress plugin's
    // SUMMARY_TTL.
    const SUMMARY_TTL = 240; // seconds

    protected function getInput()
    {
        $params      = $this->form->getData()->get('params', new \stdClass());
        $token       = (string) ($params->plugin_token ?? '');
        $websiteId   = (string) ($params->website_id ?? '');
        $trackingId  = (string) ($params->tracking_id ?? '');
        $summaryJson = (string) ($params->summary_cache ?? '');
        $cachedAt    = (int) ($params->summary_cached_at ?? 0);

        // Not Uri::root(): that resolves to the public site root regardless of
        // which app is running, so a request built from it lands on the
        // front-end's com_ajax (a separate login/session realm from
        // /administrator/) — an admin authenticated only in the backend shows
        // up there as a guest and every authorise() check fails. Uri::base()
        // reflects whatever app is currently executing, which for this field
        // (only ever rendered inside /administrator/) is what we want.
        $ajaxUrl = rtrim(Uri::base(), '/') . '/index.php?option=com_ajax&plugin=sitevigil&group=system&format=json';

        $summary = null;
        $disconnectedWarning = null;

        if ('' !== $token) {
            $summary = $this->fetchSummary($token, $summaryJson, $cachedAt);
            if (!empty($summary['disconnected'])) {
                // fetchSummary() already cleared plugin_token/website_id
                // server-side (401/404 handling below) — fall through to the
                // connect hero same as WordPress does for this state.
                $token = '';
                $disconnectedWarning = "Disconnected from Site Vigil — the connection was reset. Reconnect below.";
            }
        }

        $showConnectHero = '' === $token;

        ob_start();
        ?>
        <div class="card svc-card" id="site-vigil-connector">
            <div class="svc-brandbar">
                <div class="svc-brandmark"><?php echo $this->icon('mark'); ?></div>
                <span class="svc-brand-name">Site Vigil</span>
                <?php if (!$showConnectHero && '' !== $trackingId) : ?>
                    <span class="svc-brand-meta">Tracking ID: <span class="svc-mono"><?php echo htmlspecialchars($trackingId, ENT_QUOTES); ?></span></span>
                <?php endif; ?>
            </div>

            <div class="svc-body">
                <?php if ($showConnectHero) : ?>
                    <?php if ($disconnectedWarning) : ?>
                        <div class="alert alert-warning"><?php echo htmlspecialchars($disconnectedWarning, ENT_QUOTES); ?></div>
                    <?php endif; ?>
                    <?php if ('' !== $trackingId) : ?>
                        <?php // Tracking ID without a connection: reset from the dashboard, or an older setup. ?>
                        <div class="alert alert-info">
                            <p>Visitor tracking is still on for this site, even though it isn't connected.</p>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="siteVigilAction('disconnect')">Stop visitor tracking</button>
                        </div>
                    <?php endif; ?>
                    <?php echo $this->renderConnectHero($ajaxUrl); ?>
                <?php else : ?>
                    <?php echo $this->renderWidget($summary, $websiteId); ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
        echo $this->styles() . $this->script($ajaxUrl);
        return ob_get_clean();
    }

    private function renderConnectHero($ajaxUrl)
    {
        // CSRF/account-linking guard, mirrors the WordPress plugin's
        // connect_url()/handle_redirect_callback() pair: the "callback"
        // action below is a real off-site browser redirect (can't use a
        // Joomla form token), so without this a crafted
        // ...&sv_action=callback&code=<attacker-owned-code> link could
        // silently re-pair this site to the attacker's Site Vigil account.
        // Stored in this admin's own session (not #__extensions params) since
        // it's a one-shot value scoped to a single in-flight connect attempt,
        // not plugin configuration.
        $state = bin2hex(random_bytes(16));
        Factory::getApplication()->getSession()->set('sitevigil.connect_state', $state);

        $connectUrl = self::APP_URL . '/connect?' . http_build_query([
            'return_url'     => $ajaxUrl . '&sv_action=callback&format=raw',
            'site_url'       => rtrim(Uri::root(), '/') . '/',
            'plugin'         => 'joomla',
            'plugin_version' => defined('SITE_VIGIL_JOOMLA_VERSION') ? SITE_VIGIL_JOOMLA_VERSION : '',
            'state'          => $state,
        ]);

        ob_start();
        ?>
        <div class="svc-connect-hero">
            <h2>Let's connect this site</h2>
            <p>Link this site to your Site Vigil dashboard to see uptime, SSL, domain, and visitor stats right here in the Joomla admin. One step sets up tracking and monitoring together — no separate tracking ID to copy.</p>
            <div class="svc-data-notice">
                <strong>Connecting turns on visitor tracking.</strong>
                Your public pages will send Site Vigil the page visited, the referring page, a random session ID, and browser details. Site Vigil uses the visitor's IP address to work out an approximate location and an anonymous visitor ID, but doesn't store the address. No cookies are used. You can stop this at any time with Disconnect.
                <a href="<?php echo self::TERMS_URL; ?>" target="_blank" rel="noopener noreferrer">Terms</a> ·
                <a href="<?php echo self::PRIVACY_URL; ?>" target="_blank" rel="noopener noreferrer">Privacy policy</a>
            </div>
            <p class="svc-connect-primary">
                <a href="<?php echo htmlspecialchars($connectUrl, ENT_QUOTES); ?>" class="btn btn-primary btn-lg svc-btn-icon" target="_blank" rel="noopener noreferrer">
                    <?php echo $this->icon('connect'); ?> Connect automatically
                </a>
            </p>
            <div class="svc-trust-line"><?php echo $this->icon('shield'); ?> No password required — you'll approve this from your Site Vigil dashboard.</div>

            <details class="svc-manual">
                <summary><?php echo $this->icon('chev'); ?> Connect manually</summary>

                <div class="svc-fallback-note">
                    <?php echo $this->icon('warn'); ?>
                    <div>Get these from Site Vigil (Administration → Sites → this site → CMS Plugin → "Connect manually") — you're already logged in there.</div>
                </div>

                <div class="svc-field-row">
                    <label for="sv_pairing_code">Pairing code</label>
                    <input type="text" id="sv_pairing_code" class="form-control svc-mono" placeholder="XXXX-XXXX" style="max-width:220px;" />
                </div>
                <div class="svc-fallback-actions">
                    <button type="button" class="btn btn-secondary" onclick="siteVigilConnectManual()">Save</button>
                </div>
                <p class="svc-pairing-hint">Your Tracking ID is set automatically from this — no need to copy it separately.</p>
                <div id="sv_connect_error" class="alert alert-danger" style="display:none;"></div>
            </details>
        </div>
        <?php
        return ob_get_clean();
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
            // Token revoked, or the site was deleted from the dashboard —
            // forget the stale connection rather than keep showing it as live.
            $this->persistParams(['plugin_token' => '', 'website_id' => '', 'summary_cache' => '', 'summary_cached_at' => 0]);
            return ['disconnected' => true];
        }
        if (200 !== $response->code || !is_array($body)) {
            return ['error' => $body['error'] ?? 'Unexpected error fetching summary.'];
        }

        $this->persistParams(['summary_cache' => json_encode($body), 'summary_cached_at' => time()]);
        return $body;
    }

    private function renderWidget($summary, $websiteId)
    {
        if (!$summary || !empty($summary['error'])) {
            $message = $summary['error'] ?? 'Unexpected error fetching summary.';
            return '<div class="alert alert-danger">' . htmlspecialchars($message, ENT_QUOTES) . '</div>';
        }

        $statusMeta = [
            'ONLINE'   => ['label' => 'Online',   'class' => 'svc-online'],
            'DEGRADED' => ['label' => 'Degraded', 'class' => 'svc-degraded'],
            'OFFLINE'  => ['label' => 'Down',      'class' => 'svc-down'],
        ];
        $status = $summary['status'] ?? 'ONLINE';
        $meta   = $statusMeta[$status] ?? ['label' => ucfirst(strtolower($status)), 'class' => 'svc-online'];
        $lastIncident = $summary['last_incident'] ?? null;

        // v1 fallback per spec §4 — no SSO magic-link precedent exists
        // anywhere in the dashboard yet, so this defers to a plain login redirect.
        $deepLink = self::APP_URL . '/login?redirect=' . rawurlencode('/site/' . $websiteId);

        ob_start();
        ?>
        <div class="svc-status-row">
            <span class="svc-pulse-dot <?php echo $meta['class']; ?>"></span>
            <span class="svc-status-text <?php echo $meta['class']; ?>"><?php echo htmlspecialchars($meta['label'], ENT_QUOTES); ?></span>
            <span class="svc-status-meta">
                <?php if ('OFFLINE' === $status && $lastIncident) : ?>
                    Since <?php echo htmlspecialchars($this->humanTimeDiff(strtotime($lastIncident['started_at'])), ENT_QUOTES); ?> ago
                <?php elseif (!empty($summary['generated_at'])) : ?>
                    Checked <?php echo htmlspecialchars($this->humanTimeDiff(strtotime($summary['generated_at'])), ENT_QUOTES); ?> ago
                <?php endif; ?>
            </span>
        </div>

        <?php if ('OFFLINE' === $status) : ?>
            <p class="svc-lede">We're watching closely and will alert you the moment it recovers.</p>
            <div class="svc-alert-banner">
                <?php echo $this->icon('warn'); ?>
                <div><b>Confirmed before alerting</b> — this isn't a one&#8209;off blip. Site owners have been notified.</div>
            </div>
        <?php elseif ('DEGRADED' === $status) : ?>
            <p class="svc-lede">Responding, but with some failed or slow checks recently.</p>
        <?php else : ?>
            <p class="svc-lede">Everything's healthy — monitored from Site Vigil's own regions.</p>
        <?php endif; ?>

        <div class="svc-stats">
            <div class="svc-stat">
                <span class="svc-stat__label"><?php echo $this->icon('active'); ?>Active now</span>
                <span class="svc-stat__value"><?php echo (int) ($summary['active_now'] ?? 0); ?></span>
            </div>
            <div class="svc-stat">
                <span class="svc-stat__label"><?php echo $this->icon('sessions'); ?>Sessions today</span>
                <span class="svc-stat__value"><?php echo (int) ($summary['sessions_today'] ?? 0); ?></span>
            </div>
            <div class="svc-stat">
                <span class="svc-stat__label"><?php echo $this->icon('response'); ?>Avg response</span>
                <?php if (isset($summary['avg_response_ms']) && null !== $summary['avg_response_ms']) : ?>
                    <span class="svc-stat__value"><?php echo (int) $summary['avg_response_ms']; ?><span class="svc-stat__unit">ms</span></span>
                <?php else : ?>
                    <span class="svc-stat__value svc-stat__value--muted">—</span>
                <?php endif; ?>
            </div>
            <div class="svc-stat">
                <span class="svc-stat__label"><?php echo $this->icon('uptime'); ?>Uptime (30d)</span>
                <span class="svc-stat__value <?php echo isset($summary['uptime_pct_30d']) && $summary['uptime_pct_30d'] < 99 ? 'svc-stat__value--warn' : ''; ?>">
                    <?php echo isset($summary['uptime_pct_30d']) ? htmlspecialchars((string) $summary['uptime_pct_30d'], ENT_QUOTES) . '%' : '—'; ?>
                </span>
            </div>
            <div class="svc-stat">
                <span class="svc-stat__label"><?php echo $this->icon('domain'); ?>Domain expires</span>
                <?php if (isset($summary['domain_days_remaining']) && null !== $summary['domain_days_remaining']) : ?>
                    <span class="svc-stat__value"><?php echo (int) $summary['domain_days_remaining']; ?> <span class="svc-stat__unit">days</span></span>
                <?php else : ?>
                    <span class="svc-stat__value svc-stat__value--muted">Not watched yet</span>
                <?php endif; ?>
            </div>
            <div class="svc-stat">
                <span class="svc-stat__label"><?php echo $this->icon('ssl'); ?>SSL certificate</span>
                <?php if (isset($summary['ssl_days_remaining']) && null !== $summary['ssl_days_remaining']) : ?>
                    <span class="svc-stat__value"><?php echo (int) $summary['ssl_days_remaining']; ?> <span class="svc-stat__unit">days</span></span>
                <?php else : ?>
                    <span class="svc-stat__value svc-stat__value--muted">Not watched yet</span>
                <?php endif; ?>
            </div>
        </div>

        <?php if ('OFFLINE' !== $status) : ?>
        <div class="svc-incident-line <?php echo $lastIncident ? '' : 'svc-none'; ?>">
            <?php echo $this->icon('check'); ?>
            <?php if ($lastIncident) : ?>
                <?php $endedAt = strtotime($lastIncident['started_at']) + ((int) $lastIncident['duration_minutes'] * 60); ?>
                All clear for <b><?php echo htmlspecialchars($this->humanTimeDiff($endedAt), ENT_QUOTES); ?></b>
                — last issue was a <?php echo (int) $lastIncident['duration_minutes']; ?>&#8209;minute outage.
            <?php else : ?>
                No incidents in the last 30 days.
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="svc-actions" id="svc-actions">
            <a href="<?php echo htmlspecialchars($deepLink, ENT_QUOTES); ?>" class="btn btn-primary<?php echo 'OFFLINE' === $status ? ' svc-btn-danger' : ''; ?>" target="_blank" rel="noopener noreferrer">
                <?php echo 'OFFLINE' === $status ? 'View incident' : 'View full dashboard'; ?> <?php echo $this->icon('arrow'); ?>
            </a>
            <button type="button" class="btn btn-secondary" onclick="siteVigilAction('refresh')">Refresh</button>
            <button type="button" class="btn btn-link text-danger svc-danger-link" onclick="svcShowDisconnectConfirm()">Disconnect</button>
        </div>
        <div class="svc-confirm" id="svc-confirm" style="display:none;">
            <p>Disconnect this site from Site Vigil? Visitor tracking on this site stops, and status is no longer shown here until you reconnect. Uptime checks continue until you remove the site from your Site Vigil dashboard.</p>
            <div class="svc-confirm__actions">
                <button type="button" class="btn btn-secondary" onclick="svcHideDisconnectConfirm()">Cancel</button>
                <button type="button" class="btn btn-danger" onclick="siteVigilAction('disconnect')">Disconnect</button>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /** No Joomla equivalent of WordPress's human_time_diff() — takes a unix timestamp, not an ISO string. */
    private function humanTimeDiff($fromTimestamp)
    {
        $diff = max(0, time() - (int) $fromTimestamp);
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

    // ---- inline icon set, ported 1:1 from the WordPress plugin's icon() so both stay visually identical ----
    private function icon($name)
    {
        $icons = [
            // Pulse-line brand mark from site-vigil-shared/brand/site-vigil-mark.svg,
            // scaled to this 24x24 icon grid — replaces the earlier placeholder shield.
            'mark'      => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="21.6,12 18,12 15,21 9,3 6,12 2.4,12"/></svg>',
            'shield'    => '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>',
            'connect'   => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><path d="M15 3h6v6"/><path d="M10 14 21 3"/></svg>',
            'chev'      => '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M9 6l6 6-6 6"/></svg>',
            'warn'      => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M12 9v4M12 17h.01M10.3 3.9 2 18a2 2 0 0 0 1.7 3h16.6a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg>',
            'active'    => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><circle cx="12" cy="12" r="3"/><circle cx="12" cy="12" r="9"/></svg>',
            'sessions'  => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><circle cx="9" cy="7" r="3.2"/><path d="M2.5 20c0-3.5 3-6 6.5-6s6.5 2.5 6.5 6"/></svg>',
            'uptime'    => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M12 20a8 8 0 1 0 0-16 8 8 0 0 0 0 16z"/><path d="M12 8v4l3 3"/></svg>',
            'domain'    => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>',
            'ssl'       => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M12 22s8-4.5 8-11V5l-8-3-8 3v6c0 6.5 8 11 8 11z"/></svg>',
            'response'  => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M13 2 3 14h8l-1 8 10-12h-8l1-8z"/></svg>',
            'check'     => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>',
            'arrow'     => '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg>',
        ];
        return isset($icons[$name]) ? $icons[$name] : '';
    }

    /** Persists directly to this plugin's #__extensions row — same purpose as WP's update_option(). */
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

    /**
     * Styling ported from the WordPress plugin's print_styles(), same
     * svc-* class names and colour variables, scoped under #site-vigil-connector
     * so it can't leak into the rest of the Joomla admin theme. Interactive
     * elements (buttons, alerts) reuse Joomla's own .btn/.alert Bootstrap
     * classes instead of redefining them — only layout, colour, and the
     * pulse-dot animation are custom here.
     *
     * Surface/text colours below deliberately avoid Atum''s --card-* family
     * (--card-bg, --card-color, --card-border-color): stock Bootstrap 5.3
     * has .card locally re-declare --card-color/--card-border-color to an
     * *empty* value (see administrator/templates/atum''s compiled
     * template.css, the .card ruleset) so its own nested .card-body can
     * resolve them via inheritance from further out — but read directly,
     * var(--card-color, #1d2327) does NOT fall back to the hex here, because
     * the property IS defined (just empty), so the fallback never fires and
     * text silently goes invalid/invisible. Sidestepped entirely by using
     * the plain page-level tokens instead (--body-bg, --body-color,
     * --border-color, --secondary-color, --tertiary-bg/-color, and the
     * --*-bg-subtle/-border-subtle/-text-emphasis triplets) — Atum keeps
     * these concrete (never empty) in both [data-bs-theme="light"] and
     * [data-bs-theme="dark"], and since every one of them is read here
     * consistently, the card, its borders, and its text all flip together
     * with the admin theme instead of only some of them moving.
     */
    private function styles()
    {
        return '<style>
            #site-vigil-connector{
                --sv-teal:#298E7A; --sv-teal-dark:#1F6E5E;
                --sv-success:#16A34A; --sv-success-tint:var(--success-bg-subtle, #EDFBF2);
                --sv-danger:#DC2626; --sv-danger-tint:var(--danger-bg-subtle, #FDF0F0);
                --sv-warning:#D97706; --sv-warning-tint:var(--warning-bg-subtle, #FEF6E9);
                --svc-border:var(--border-color, #dcdcde); --svc-ink:var(--body-color, #1d2327); --svc-muted:var(--secondary-color, #6b7280);
                background:var(--body-bg, #fff); border:1px solid var(--svc-border); border-radius:10px;
                max-width:820px; overflow:hidden;
            }
            #site-vigil-connector .svc-mono{ font-family:ui-monospace,SFMono-Regular,Consolas,"Liberation Mono",monospace; }
            #site-vigil-connector .svc-brandbar{ display:flex; align-items:center; gap:10px; padding:14px 20px; border-bottom:1px solid var(--svc-border); }
            #site-vigil-connector .svc-brandmark{ width:26px; height:26px; border-radius:7px; background:linear-gradient(135deg,var(--sv-teal),var(--sv-teal-dark)); display:flex; align-items:center; justify-content:center; flex-shrink:0; }
            #site-vigil-connector .svc-brand-name{ font-weight:600; font-size:15px; letter-spacing:-.01em; color:var(--svc-ink); }
            #site-vigil-connector .svc-brand-meta{ margin-left:auto; font-size:12.5px; color:var(--svc-muted); }
            #site-vigil-connector .svc-body{ padding:20px; }

            #site-vigil-connector .svc-connect-hero h2{ font-size:17px; margin:0 0 6px; font-weight:600; letter-spacing:-.01em; color:var(--svc-ink); }
            #site-vigil-connector .svc-connect-hero p{ font-size:13.5px; color:var(--svc-muted); line-height:1.55; margin:0 0 18px; max-width:52ch; }
            #site-vigil-connector .svc-data-notice{ font-size:13px; line-height:1.55; color:var(--svc-ink); background:var(--tertiary-bg, #f6f7f7); border:1px solid var(--svc-border); border-radius:7px; padding:12px 14px; margin:0 0 18px; max-width:64ch; }
            #site-vigil-connector .svc-connect-primary{ margin:0 0 12px; }
            #site-vigil-connector .svc-btn-icon{ display:inline-flex; align-items:center; gap:7px; }
            #site-vigil-connector .svc-trust-line{ display:flex; align-items:center; gap:7px; font-size:12px; color:var(--svc-muted); margin-top:6px; }
            #site-vigil-connector .svc-manual{ margin-top:18px; padding-top:16px; border-top:1px solid var(--svc-border); }
            #site-vigil-connector .svc-manual summary{ cursor:pointer; font-size:13px; color:var(--sv-teal); font-weight:600; list-style:none; display:flex; align-items:center; gap:6px; }
            #site-vigil-connector .svc-manual summary::-webkit-details-marker{ display:none; }
            #site-vigil-connector .svc-manual summary svg{ transition:.15s; }
            #site-vigil-connector .svc-manual[open] summary svg{ transform:rotate(90deg); }
            #site-vigil-connector .svc-fallback-note{ display:flex; gap:8px; align-items:flex-start; background:var(--sv-warning-tint); border:1px solid var(--warning-border-subtle, #f3ddb2); border-radius:7px; padding:10px 12px; margin-top:12px; font-size:12px; color:var(--warning-text-emphasis, #7a5205); line-height:1.5; }
            #site-vigil-connector .svc-fallback-note svg{ flex-shrink:0; margin-top:1px; }
            #site-vigil-connector .svc-field-row{ margin-top:10px; }
            #site-vigil-connector .svc-field-row label{ display:block; font-size:11.5px; font-weight:600; color:var(--svc-muted); text-transform:uppercase; letter-spacing:.03em; margin-bottom:5px; }
            #site-vigil-connector .svc-fallback-actions{ margin-top:12px; }
            #site-vigil-connector .svc-pairing-hint{ font-size:11.5px; color:var(--svc-muted); margin-top:8px; line-height:1.5; }

            #site-vigil-connector .svc-status-row{ display:flex; align-items:center; gap:12px; margin-bottom:4px; }
            #site-vigil-connector .svc-pulse-dot{ position:relative; width:10px; height:10px; border-radius:50%; flex-shrink:0; }
            #site-vigil-connector .svc-pulse-dot::after{ content:""; position:absolute; inset:-6px; border-radius:50%; opacity:.35; animation:svcPulse 2.2s ease-out infinite; }
            #site-vigil-connector .svc-pulse-dot.svc-online{ background:var(--sv-success); }
            #site-vigil-connector .svc-pulse-dot.svc-online::after{ background:var(--sv-success); }
            #site-vigil-connector .svc-pulse-dot.svc-degraded{ background:var(--sv-warning); }
            #site-vigil-connector .svc-pulse-dot.svc-degraded::after{ background:var(--sv-warning); }
            #site-vigil-connector .svc-pulse-dot.svc-down{ background:var(--sv-danger); }
            #site-vigil-connector .svc-pulse-dot.svc-down::after{ background:var(--sv-danger); animation-duration:1.1s; }
            @keyframes svcPulse{ 0%{ transform:scale(.6); opacity:.5; } 100%{ transform:scale(1.9); opacity:0; } }
            #site-vigil-connector .svc-status-text{ font-weight:600; font-size:15px; }
            #site-vigil-connector .svc-status-text.svc-online{ color:var(--sv-success); }
            #site-vigil-connector .svc-status-text.svc-degraded{ color:var(--sv-warning); }
            #site-vigil-connector .svc-status-text.svc-down{ color:var(--sv-danger); }
            #site-vigil-connector .svc-status-meta{ margin-left:auto; font-size:12.5px; color:var(--svc-muted); }
            #site-vigil-connector .svc-lede{ font-size:13.5px; color:var(--svc-muted); margin:2px 0 16px; line-height:1.5; }

            #site-vigil-connector .svc-alert-banner{ display:flex; gap:10px; align-items:flex-start; background:var(--sv-danger-tint); border:1px solid var(--danger-border-subtle, #f6cccc); border-radius:8px; padding:12px 14px; margin-bottom:16px; font-size:13px; color:var(--danger-text-emphasis, #7a1f1f); line-height:1.5; }
            #site-vigil-connector .svc-alert-banner svg{ flex-shrink:0; margin-top:1px; }
            #site-vigil-connector .svc-alert-banner b{ color:inherit; }

            #site-vigil-connector .svc-stats{ display:grid; grid-template-columns:repeat(3,1fr); gap:1px; background:var(--svc-border); border:1px solid var(--svc-border); border-radius:8px; overflow:hidden; margin-bottom:16px; }
            #site-vigil-connector .svc-stat{ background:var(--tertiary-bg, #fff); padding:12px 13px; }
            #site-vigil-connector .svc-stat__label{ display:flex; align-items:center; gap:5px; font-size:10.5px; font-weight:600; text-transform:uppercase; letter-spacing:.04em; color:var(--svc-muted); margin-bottom:6px; }
            #site-vigil-connector .svc-stat__label svg{ opacity:.75; }
            #site-vigil-connector .svc-stat__value{ font-family:ui-monospace,SFMono-Regular,Consolas,monospace; font-weight:600; font-size:16px; color:var(--svc-ink); }
            #site-vigil-connector .svc-stat__value--muted{ color:var(--tertiary-color, #b8bec7); font-size:14px; }
            #site-vigil-connector .svc-stat__value--warn{ color:var(--sv-warning); }
            #site-vigil-connector .svc-stat__unit{ font-size:11px; font-weight:500; color:var(--svc-muted); }

            #site-vigil-connector .svc-incident-line{ display:flex; align-items:center; gap:8px; font-size:13px; color:var(--svc-muted); padding:11px 13px; background:var(--tertiary-bg, #fafafb); border:1px solid var(--svc-border); border-radius:8px; margin-bottom:16px; }
            #site-vigil-connector .svc-incident-line b{ color:var(--svc-ink); font-weight:600; }
            #site-vigil-connector .svc-incident-line svg{ flex-shrink:0; color:var(--sv-success); }
            #site-vigil-connector .svc-incident-line.svc-none svg{ color:var(--svc-muted); }

            #site-vigil-connector .svc-actions{ display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
            #site-vigil-connector .svc-btn-danger{ background:var(--sv-danger); border-color:var(--sv-danger); }
            #site-vigil-connector .svc-btn-danger:hover{ background:#b91c1c; border-color:#b91c1c; }
            #site-vigil-connector .svc-danger-link{ color:var(--sv-danger); margin-left:auto; text-decoration:none; opacity:.85; }
            #site-vigil-connector .svc-danger-link:hover{ opacity:1; }
            #site-vigil-connector .svc-confirm{ margin-top:16px; padding:12px 14px; border:1px solid var(--danger-border-subtle, #f6cccc); background:var(--sv-danger-tint); border-radius:6px; }
            #site-vigil-connector .svc-confirm p{ margin:0 0 10px; font-size:13px; color:var(--danger-text-emphasis, #7a1f1f); }
            #site-vigil-connector .svc-confirm__actions{ display:flex; gap:8px; }

            @media (max-width:782px){
                #site-vigil-connector .svc-stats{ grid-template-columns:repeat(2,1fr); }
            }
            @media (max-width:480px){
                #site-vigil-connector .svc-stats{ grid-template-columns:1fr; }
                #site-vigil-connector .svc-danger-link{ margin-left:0; }
            }
        </style>';
    }

    private function script($ajaxUrl)
    {
        $ajaxUrlJs = json_encode($ajaxUrl);
        $token     = Session::getFormToken(); // hex string; checked in onAjaxSitevigil()
        return '<script>
        function siteVigilConnectManual() {
            var code = document.getElementById("sv_pairing_code").value.trim();
            if (!code) { return; }
            var errEl = document.getElementById("sv_connect_error");
            errEl.style.display = "none";
            fetch(' . $ajaxUrlJs . ' + "&sv_action=manual", {
                method: "POST",
                headers: { "Content-Type": "application/x-www-form-urlencoded" },
                body: "code=" + encodeURIComponent(code) + "&' . $token . '=1",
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
            fetch(' . $ajaxUrlJs . ' + "&sv_action=" + action, {
                method: "POST",
                headers: { "Content-Type": "application/x-www-form-urlencoded" },
                body: "' . $token . '=1",
            }).then(function (r) {
                return r.json();
            }).then(function (res) {
                if (res && (res.error || res.success === false)) {
                    window.alert(res.error || res.message || "Something went wrong — please try again.");
                }
                window.location.reload();
            }).catch(function () {
                window.alert("Something went wrong. Check that you are still logged in, then try again.");
                window.location.reload();
            });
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
