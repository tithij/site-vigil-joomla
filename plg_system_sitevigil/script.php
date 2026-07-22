<?php
/**
 * @package     SiteVigil.Plugin
 * @subpackage  System.SiteVigil
 *
 * @copyright   Copyright (C) 2026 Site Vigil. All rights reserved.
 * @license     GNU General Public License version 2
 */

defined('_JEXEC') or die;

/**
 * Install/update/uninstall hook for the Site Vigil system plugin.
 *
 * There is nothing to clean up beyond what Joomla already does on its own:
 * plugin_token / website_id / summary_cache all live in this extension's own
 * #__extensions.params column (see fields/connector.php), and Joomla deletes
 * that row as part of a normal uninstall. This class exists to satisfy the
 * packaging convention (sitevigil.xml's <scriptfile>) and as the place to add
 * cleanup if a future version ever stores state outside of params.
 */
class PlgSystemSitevigilInstallerScript
{
    public function uninstall($adapter)
    {
        // Server-side revoke (the plugin_tokens row in Supabase) is not
        // reachable from here — the connector holds a plugin_token, not a
        // user session, so it can't call admin-actions itself. Disconnecting
        // from the dashboard's Admin -> Site Management before uninstalling
        // is the supported way to revoke server-side.
        return true;
    }
}
