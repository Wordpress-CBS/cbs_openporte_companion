<?php
/**
 * Plugin updater: lets WordPress update a plugin from the GitHub Releases
 * of a public repository (no credentials needed).
 *
 * Reusable: copy this file into any Wordpress-CBS plugin and add to its main file:
 *
 *   Update URI: https://github.com/Wordpress-CBS/<repo>        (plugin header)
 *
 *   require_once __DIR__ . '/includes/class-cb-plugin-updater.php';
 *   CB_Plugin_Updater::register(__FILE__, 'Wordpress-CBS/<repo>');
 *
 * A release is published by pushing a `vX.Y.Z` tag (see .github/workflows/release.yml),
 * which attaches `<repo>.zip` to the release. WordPress then shows the update
 * on the Plugins screen and handles "Update now" and auto-updates like any other plugin.
 *
 * Keep this class backwards compatible: when several plugins embed it, the copy that
 * loads first is the one that serves all of them.
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists('CB_Plugin_Updater')) {
    final class CB_Plugin_Updater
    {
        private const CACHE_TTL = 12 * HOUR_IN_SECONDS;
        private const ERROR_TTL = HOUR_IN_SECONDS;

        private string $file;
        private string $repo;
        private string $basename;
        private string $slug;

        /** @var array<string, mixed>|null */
        private ?array $pluginData = null;

        /**
         * @param string $file Absolute path of the plugin's main file (pass __FILE__).
         * @param string $repo "owner/name" of the public GitHub repository.
         */
        public static function register(string $file, string $repo): self
        {
            $updater = new self($file, $repo);
            $updater->hooks();

            return $updater;
        }

        private function __construct(string $file, string $repo)
        {
            $this->file     = $file;
            $this->repo     = $repo;
            $this->basename = plugin_basename($file);
            $this->slug     = dirname($this->basename);
        }

        private function hooks(): void
        {
            // Fires for plugins whose "Update URI" header points at github.com (WP 5.8+).
            add_filter('update_plugins_github.com', [$this, 'filterUpdate'], 10, 3);
            add_filter('plugins_api', [$this, 'filterPluginInfo'], 10, 3);
            add_filter('upgrader_source_selection', [$this, 'fixSourceFolder'], 10, 4);
            add_filter('plugin_action_links_' . $this->basename, [$this, 'actionLinks']);
            add_action('admin_init', [$this, 'handleManualCheck']);
        }

        /**
         * @param array<string, mixed>|false $update
         * @param array<string, mixed>       $pluginData
         *
         * @return array<string, mixed>|false
         */
        public function filterUpdate($update, array $pluginData, string $pluginFile)
        {
            if ($pluginFile !== $this->basename) {
                return $update;
            }

            $release = $this->latestRelease();

            if ($release === null) {
                return $update;
            }

            return [
                'id'           => 'github.com/' . $this->repo,
                'slug'         => $this->slug,
                'plugin'       => $this->basename,
                'version'      => $release['version'],
                'url'          => $release['url'],
                'package'      => $release['package'],
                'tested'       => '',
                'requires_php' => (string) ($pluginData['RequiresPHP'] ?? ''),
            ];
        }

        /**
         * Data for the "View details" modal.
         *
         * @param false|object|array<string, mixed> $result
         *
         * @return false|object|array<string, mixed>
         */
        public function filterPluginInfo($result, string $action, object $args)
        {
            if ($action !== 'plugin_information' || ($args->slug ?? '') !== $this->slug) {
                return $result;
            }

            $release = $this->latestRelease();
            $data    = $this->pluginData();

            if ($release === null) {
                return $result;
            }

            return (object) [
                'name'          => (string) $data['Name'],
                'slug'          => $this->slug,
                'version'       => $release['version'],
                'author'        => (string) $data['Author'],
                'homepage'      => $release['url'],
                'requires'      => (string) ($data['RequiresWP'] ?? ''),
                'requires_php'  => (string) ($data['RequiresPHP'] ?? ''),
                'last_updated'  => $release['published'],
                'download_link' => $release['package'],
                'sections'      => [
                    'description' => wp_kses_post(wpautop((string) $data['Description'])),
                    'changelog'   => wp_kses_post(wpautop(esc_html($release['notes']))),
                ],
            ];
        }

        /**
         * The extracted folder is named after the repository (or `<repo>-<sha>/` for GitHub's
         * source zip), which can differ from the folder the plugin is installed in. Rename it
         * so WordPress updates the existing plugin instead of installing a second copy.
         *
         * @param string|\WP_Error      $source
         * @param array<string, mixed>  $hookExtra
         *
         * @return string|\WP_Error
         */
        public function fixSourceFolder($source, string $remoteSource, $upgrader, array $hookExtra = [])
        {
            if (is_wp_error($source) || ($hookExtra['plugin'] ?? '') !== $this->basename) {
                return $source;
            }

            $target = trailingslashit($remoteSource) . $this->slug . '/';

            if (trailingslashit($source) === $target) {
                return $source;
            }

            global $wp_filesystem;

            if ($wp_filesystem && $wp_filesystem->move($source, $target, true)) {
                return $target;
            }

            return new \WP_Error('cb_updater_rename', 'Could not rename the downloaded plugin folder.');
        }

        /**
         * @param array<int|string, string> $links
         *
         * @return array<int|string, string>
         */
        public function actionLinks(array $links): array
        {
            $url = wp_nonce_url(
                add_query_arg(['cb_updater_check' => $this->slug], self_admin_url('plugins.php')),
                'cb_updater_check_' . $this->slug
            );

            $links[] = '<a href="' . esc_url($url) . '">' . esc_html__('Check for updates', 'cb_openporte_companion') . '</a>';

            return $links;
        }

        public function handleManualCheck(): void
        {
            if (($_GET['cb_updater_check'] ?? '') !== $this->slug || ! current_user_can('update_plugins')) {
                return;
            }

            check_admin_referer('cb_updater_check_' . $this->slug);

            delete_transient($this->cacheKey());
            delete_site_transient('update_plugins');

            wp_safe_redirect(self_admin_url('plugins.php'));
            exit;
        }

        /**
         * @return array{version: string, package: string, url: string, notes: string, published: string}|null
         */
        private function latestRelease(): ?array
        {
            $cached = get_transient($this->cacheKey());

            if (is_array($cached)) {
                return $cached['release'] ?? null;
            }

            $release = $this->fetchLatestRelease();

            set_transient(
                $this->cacheKey(),
                ['release' => $release],
                $release === null ? self::ERROR_TTL : self::CACHE_TTL
            );

            return $release;
        }

        /**
         * @return array{version: string, package: string, url: string, notes: string, published: string}|null
         */
        private function fetchLatestRelease(): ?array
        {
            $response = wp_remote_get(
                'https://api.github.com/repos/' . $this->repo . '/releases/latest',
                [
                    'timeout' => 10,
                    'headers' => [
                        'Accept'     => 'application/vnd.github+json',
                        'User-Agent' => 'cb-plugin-updater',
                    ],
                ]
            );

            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                return null;
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);

            if (! is_array($body) || empty($body['tag_name']) || ! empty($body['draft']) || ! empty($body['prerelease'])) {
                return null;
            }

            $package = (string) ($body['zipball_url'] ?? '');

            foreach ((array) ($body['assets'] ?? []) as $asset) {
                if (substr((string) ($asset['name'] ?? ''), -4) === '.zip' && ! empty($asset['browser_download_url'])) {
                    $package = (string) $asset['browser_download_url'];
                    break;
                }
            }

            if ($package === '') {
                return null;
            }

            return [
                'version'   => ltrim((string) $body['tag_name'], 'vV'),
                'package'   => $package,
                'url'       => (string) ($body['html_url'] ?? 'https://github.com/' . $this->repo),
                'notes'     => (string) ($body['body'] ?? ''),
                'published' => (string) ($body['published_at'] ?? ''),
            ];
        }

        /**
         * @return array<string, mixed>
         */
        private function pluginData(): array
        {
            if ($this->pluginData === null) {
                if (! function_exists('get_plugin_data')) {
                    require_once ABSPATH . 'wp-admin/includes/plugin.php';
                }

                $this->pluginData = get_plugin_data($this->file, false, false);
            }

            return $this->pluginData;
        }

        private function cacheKey(): string
        {
            return 'cb_updater_' . md5($this->repo);
        }
    }
}
