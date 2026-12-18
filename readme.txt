=== Tracsoft AI ===
Version 1.1.1
Requires WordPress 6.9 or later, PHP 8.0 or later, HTTPS and the WordPress MCP Adapter.
License GPL-2.0-or-later. See LICENSE.

An administrator chooses which abilities to expose. Each person connects an AI app with the site's MCP URL, signs into WordPress and approves access. Administrators can check Activity Log and disconnect an app under Connections → Active grants.

== Kadence and upgrading from Tracsoft AI 1.0 ==

1. Back up the database and plugins. Deactivate standalone Tracsoft Kadence MCP. Its WordPress Delete action removes saved settings and role permissions. Move its inactive folder outside wp-content/plugins through your host instead.
2. Upload this ZIP and replace Tracsoft AI 1.0 in place. Existing Tracsoft AI connections stay active. Saved Kadence settings, endpoint choices and role permissions carry over. If the standalone Kadence plugin remains active, the bundled module waits for deactivation.
3. In Settings → Tracsoft AI → Abilities, expand Kadence. Enable Kadence, choose tools and click Save Kadence settings. There are 24 read tools and 28 write tools. New installations start with all Kadence tools off. Allow administrator writes separately only when needed. The WordPress ability buttons below do not change these settings.
4. The dedicated endpoint is the default. After enabling at least one tool, copy the Kadence URL from Connections and add it as a separate OAuth connection. The usual path is /wp-json/mcp/kadence. Keep the WordPress connection for general abilities. If a site already uses the shared endpoint, its Kadence tools remain there.
5. Try kadence/list-blocks with a permitted account and check Activity Log. The module provides MCP access to installed Kadence features. Install the theme, blocks and Pro products separately where needed.

== First installation and migration from standalone plugins ==

1. Start on staging. Back up the database and plugin folders. Keep MCP Adapter active.
2. Deactivate Enable Abilities for MCP and MCP OAuth Bridge. Do not use WordPress Delete or bulk delete. Their uninstallers remove shared data. Move the two inactive folders out of wp-content/plugins using the hosting file manager or SFTP.
3. Upload the Tracsoft AI ZIP under Plugins → Add Plugin and activate it. First activation clears existing bridge grants, pending codes, access tokens and refresh tokens. It retains client registrations, bridge settings, ability choices and the activity log. Later reactivations keep new grants.
4. In Settings → Tracsoft AI, review Abilities and Connections → OAuth settings. Fresh installs allow administrators by default. Check protected routes and role access before connecting.
5. Under Connections → Host check, run the check on the deployed site. Confirm the MCP endpoint, discovery and Authorization header pass through the hosting stack. Exclude MCP and OAuth endpoints from caching. The bridge includes /mcp-oauth/ discovery alternatives and optional root fallback routes. Client support varies.
6. Under Connections → Connect, copy the MCP Adapter server URL. Reconnect each app with OAuth and approve access. Replace old /wp-json/mcp/mcp-oauth-server URLs. Verify discovery and a read operation, then check Active grants and Activity Log.
7. The old single-admin key is unsupported. WordPress application passwords are independent. Revoke any unused ones in the relevant user profiles.

To roll back, deactivate Tracsoft AI and restore the original plugin folders. Reactivate the original plugins and reconnect users. Deleting Tracsoft AI runs its uninstaller and removes shared data. Restoring an earlier database backup can also restore previously valid credentials.

== Credits and changes ==

Tracsoft combined Enable Abilities for MCP 3.2.1 by Fabio Montenegro (https://mcp.fabiomontenegro.com/) and MCP OAuth Bridge 1.0.0 on December 17, 2026. The original connector UI, OAuth library and single-admin key were removed. The bridge now supplies authentication, connection management and diagnostics in one settings page. Existing ability identifiers and storage names are retained for compatibility.

Version 1.1.0 integrates Tracsoft Kadence MCP 1.27.1.4, based on MCP Abilities — Kadence by Joost Adams, under GPL-2.0-or-later. The standalone updater and submenu are omitted. Tracsoft AI supplies the settings page, logging and plugin lifecycle.

== Updates from GitHub ==

Install 1.1.1 manually on older sites by uploading tracsoft-ai.zip through Plugins → Add Plugin and replacing the existing copy. Keep Tracsoft AI active. WordPress will check the public GitHub releases API during plugin update checks. The request identifies the plugin version and does not need a GitHub token. Use Dashboard → Updates → Check again to refresh. Release metadata is cached for five minutes. Automatic installation follows the site's WordPress auto-update settings.

Maintainers should bump both version fields in tracsoft-ai.php and the version in readme.txt. A push to main builds a stable release for each new version. Use the tracsoft-ai.zip release asset for installation.
