<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress;

use CardanoPress\Foundation\AbstractInstaller;
use CardanoPress\Traits\HasSettingsLink;
use CardanoPress\Traits\Noticeable;

/** @property Application $application */
class Installer extends AbstractInstaller
{
    use HasSettingsLink;
    use Noticeable;

    protected Compatibility $compatibility;

    public const DATA_PREFIX = 'cardanopress_';

    protected function initialize(): void
    {
        $this->compatibility = new Compatibility($this->getLogger());

        $this->setSettingsLinkUrl(admin_url('admin.php?page=' . Admin::OPTION_KEY));

        // While plugins load, the cookie constants may not exist yet (network activation),
        // and plugins loading later may still authenticate the user.
        if (did_action('init')) {
            $this->setProfile($this->application->userProfile());
        } else {
            add_action('init', function (): void {
                $this->setProfile($this->application->userProfile());
            }, 0);
        }
    }

    public function setupHooks(): void
    {
        parent::setupHooks();
        $this->setupNotices();

        add_action('plugins_loaded', [$this, 'loaded'], -1);
        add_action('admin_notices', [$this, 'noticeApplicationNotReady']);
        add_action('admin_notices', [$this, 'noticeBlockfrostShutdown']);
        add_action('network_admin_notices', [$this, 'noticeBlockfrostShutdown']);
        add_action('admin_notices', [$this, 'noticePluginReview']);
        add_action('admin_notices', [$this, 'noticePossibleIssues']);
        add_action('admin_notices', [$this, 'noticeMemberPages']);
        add_action('wp_ajax_cardanopress_compatibility_check', [$this, 'compatibilityCheckAction']);
        add_action('wp_ajax_cardanopress_create_pages', [$this, 'createPagesAction']);
        add_action('after_switch_theme', [$this, 'doActivate']);
        add_action('init', [$this->compatibility, 'load']);
        add_action(self::DATA_PREFIX . 'activating', [$this, 'doActivate']);
        add_action(self::DATA_PREFIX . 'upgrading', [$this, 'doUpgrade'], 10, 2);
        add_filter('plugin_action_links_' . $this->pluginBaseName, [$this, 'mergeSettingsLink']);
    }

    public function loaded(): void
    {
        do_action(static::DATA_PREFIX . 'loaded');

        if ('activated' === $this->compatibility->getStatus()) {
            $this->compatibility->run();
        }
    }

    public function noticeApplicationNotReady(): void
    {
        if ($this->application->isReady()) {
            return;
        }

        ?>
        <div class="notice notice-info">
            <p>
                <?php echo wp_kses(
                    sprintf(
                        /* translators: %s: plugin name */
                        __('%s requires Blockfrost API Token.', 'cardanopress'),
                        '<strong>' . $this->application->getData('Name') . '</strong>',
                    ),
                    'strong'
                ); ?>
                <?php echo wp_kses($this->getSettingsLink(__('Please set here', 'cardanopress'), '_blank'), [
                    'a' => [
                        'href' => [],
                        'target' => [],
                    ],
                ]); ?>
            </p>
        </div>
        <?php
    }

    /**
     * Must stay readable until the PHP update is done, so it can only be dismissed once the site runs 8.2+.
     */
    public function noticeBlockfrostShutdown(): void
    {
        if (! current_user_can(is_network_admin() ? 'manage_network_plugins' : 'activate_plugins')) {
            return;
        }

        $phpVersion = $this->phpVersion();
        $requiredPhp = '8.2';
        $dismissible = version_compare($phpVersion, $requiredPhp, '>=');

        if ($dismissible && ! $this->shouldNotice('blockfrost')) {
            return;
        }

        ?>
        <div
            class="notice notice-warning<?php echo $dismissible ? ' is-dismissible' : ''; ?> cardanopress-notice"
            id="<?php echo esc_attr($this->noticeId('blockfrost')); ?>"
        >
            <p>
                <?php echo wp_kses(
                    sprintf(
                        /* translators: %s: plugin name */
                        __('%s: Blockfrost is shutting down.', 'cardanopress'),
                        '<strong>' . $this->application->getData('Name') . '</strong>',
                    ),
                    'strong'
                ); ?>
                <?php echo esc_html__(
                    'Its Preview network closes on December 15, 2026, Preprod on December 30, 2026 and Mainnet on January 31, 2027.', // phpcs:ignore Generic.Files.LineLength.TooLong
                    'cardanopress'
                ); ?>
            </p>
            <p>
                <?php echo esc_html(
                    sprintf(
                        /* translators: 1: required PHP version, 2: current PHP version */
                        __('CardanoPress 2.0 moves chain data to Demeter and requires PHP %1$s or higher. This site runs PHP %2$s.', 'cardanopress'), // phpcs:ignore Generic.Files.LineLength.TooLong
                        $requiredPhp,
                        $phpVersion,
                    )
                ); ?>
            </p>
            <?php if (! $dismissible) : ?>
            <p>
                <?php echo wp_kses(
                    sprintf(
                        /* translators: %s: site health info link */
                        __('Please update PHP in your %s before updating to CardanoPress 2.0.', 'cardanopress'),
                        sprintf(
                            '<a href="%s" target="_blank">%s</a>',
                            admin_url('site-health.php?tab=debug'),
                            __('server setup', 'cardanopress'),
                        ),
                    ),
                    [
                        'a' => [
                            'href' => [],
                            'target' => [],
                        ],
                    ]
                ); ?>
                <?php echo wp_kses(
                    sprintf(
                        '<a href="https://wordpress.org/support/update-php/" target="_blank">%s</a>',
                        __('Need help?', 'cardanopress'),
                    ),
                    [
                        'a' => [
                            'href' => [],
                            'target' => [],
                        ],
                    ]
                ); ?>
            </p>
            <?php endif; ?>
        </div>
        <?php
    }

    protected function phpVersion(): string
    {
        return PHP_VERSION;
    }

    public function noticePluginReview(): void
    {
        if (! $this->shouldNotice('review')) {
            return;
        }

        ?>
        <div class="notice notice-info is-dismissible cardanopress-notice" id="cardanopress_notice_review">
            <p>
                <?php echo wp_kses(
                    sprintf(
                        /* translators: %s: plugin name */
                        __('Are you enjoying using %s?', 'cardanopress'),
                        '<strong>' . $this->application->getData('Name') . '</strong>',
                    ),
                    'strong'
                ); ?>
                <?php echo wp_kses(
                    sprintf(
                        sprintf(
                            /* translators: %s: action message */
                            __('Please %1$s or %1$s to let us know how we can improve.', 'cardanopress'),
                            '<a href="%s" target="_blank">%s</a>',
                        ),
                        'https://wordpress.org/support/plugin/cardanopress/reviews/',
                        __('leave a rating and review', 'cardanopress'),
                        'https://cardanopress.io/community/',
                        __('comment on the forums', 'cardanopress'),
                    ),
                    [
                        'a' => [
                            'href' => [],
                            'target' => [],
                        ],
                    ]
                ); ?>
            </p>
        </div>
        <?php
    }

    public function noticePossibleIssues(): void
    {
        if (! $this->shouldNotice('issues')) {
            return;
        }

        $status = $this->compatibility->getStatus();

        if ('activated' === $status) {
            $this->compatibility->addIssue('missed');
        }

        $issues = $this->compatibility->getIssues('checking' === $status);

        if (empty($issues)) {
            return;
        }

        /* translators: %s: plugin name */
        $count = count($issues);
        $message = _n('%s issue detected:', '%s issues detected:', $count, 'cardanopress');

        ?>
        <div class="notice notice-error is-dismissible cardanopress-notice" id="cardanopress_notice_issues">
            <p>
                <?php echo wp_kses(
                    sprintf(
                        $message,
                        '<strong>' . $this->application->getData('Name') . '</strong>',
                    ),
                    'strong'
                ); ?>
            </p>

            <ol>
                <?php foreach ($issues as $issue) : ?>
                    <li>
                        <?php echo esc_html($this->compatibility->message($issue)); ?>
                    </li>
                <?php endforeach; ?>
            </ol>

            <p>
                <button id="cardanopress_compatibility_check">
                    <?php echo _n('Re-check issue', 'Re-check issues', $count, 'cardanopress'); ?>
                </button>
                <span class="spinner" style="margin-top: -4px; float: none;"></span>
            </p>

            <script id="cardanopress-compatibility-js" type="text/javascript">
                jQuery(document).on('click', '#cardanopress_compatibility_check', function(e) {
                    e.preventDefault()

                    var $this = jQuery(this)

                    jQuery.ajax({
                        type: 'POST',
                        url: ajaxurl,
                        data: {
                            _wpnonce: '<?php echo wp_create_nonce('cardanopress_compatibility_check'); ?>',
                            action: 'cardanopress_compatibility_check'
                        },
                        beforeSend: function() {
                            $this.siblings('.spinner').addClass('is-active')
                        }
                    }).done(function() {
                        location.reload()
                    })
                })
            </script>
        </div>
        <?php
    }

    /**
     * Sites first activated on a release that skipped the member pages have none assigned.
     * Dismissal is per site, since a user's dismissed notices are shared by every site of a network.
     */
    public function noticeMemberPages(): void
    {
        $type = 'member_pages_' . get_current_blog_id();

        if (! current_user_can('manage_options') || $this->hasMemberPages() || ! $this->shouldNotice($type)) {
            return;
        }

        ?>
        <div
            class="notice notice-warning is-dismissible cardanopress-notice"
            id="<?php echo esc_attr($this->noticeId($type)); ?>"
        >
            <p>
                <?php echo wp_kses(
                    sprintf(
                        /* translators: %s: plugin name */
                        __('%s: no member pages are set.', 'cardanopress'),
                        '<strong>' . $this->application->getData('Name') . '</strong>',
                    ),
                    'strong'
                ); ?>
                <?php echo esc_html__(
                    'Create the Dashboard, Collection, Payment, Delegation and Split pages, or choose existing pages in the settings.', // phpcs:ignore Generic.Files.LineLength.TooLong
                    'cardanopress'
                ); ?>
            </p>

            <p>
                <button class="button button-primary" id="cardanopress_create_pages">
                    <?php echo esc_html__('Create pages', 'cardanopress'); ?>
                </button>
                <?php echo wp_kses($this->getSettingsLink(__('Choose pages', 'cardanopress')), [
                    'a' => [
                        'href' => [],
                    ],
                ]); ?>
                <span class="spinner" style="margin-top: -4px; float: none;"></span>
            </p>

            <script id="cardanopress-create-pages-js" type="text/javascript">
                jQuery(document).on('click', '#cardanopress_create_pages', function(e) {
                    e.preventDefault()

                    var $this = jQuery(this)

                    jQuery.ajax({
                        type: 'POST',
                        url: ajaxurl,
                        data: {
                            _wpnonce: '<?php echo wp_create_nonce('cardanopress_create_pages'); ?>',
                            action: 'cardanopress_create_pages'
                        },
                        beforeSend: function() {
                            $this.siblings('.spinner').addClass('is-active')
                        }
                    }).done(function() {
                        location.reload()
                    })
                })
            </script>
        </div>
        <?php
    }

    public function createPagesAction(): void
    {
        check_ajax_referer('cardanopress_create_pages');

        if (! current_user_can('manage_options')) {
            wp_die('-1', '', ['response' => 403]);
        }

        // A notice left open in another tab must not override the pages chosen since.
        if (! $this->hasMemberPages()) {
            $this->log(__('Creating missing pages', 'cardanopress'));
            $this->createPages();
        }

        wp_die();
    }

    private function hasMemberPages(): bool
    {
        $optionsValue = (array) get_option(Admin::OPTION_KEY, []);

        foreach (Admin::PAGES as $page) {
            if (! empty($optionsValue['member_' . $page])) {
                return true;
            }
        }

        return false;
    }

    private function createPages(): void
    {
        $path = plugin_dir_path($this->application->getPluginFile());

        (new Templates($path . 'templates'))->createPages();
    }

    public function compatibilityCheckAction(): void
    {
        check_ajax_referer('cardanopress_compatibility_check');

        if (! current_user_can('activate_plugins')) {
            wp_die('-1', '', ['response' => 403]);
        }

        $this->doActivate();
        $this->log('Checking ' . $this->pluginNameAndVersion);

        wp_die();
    }

    public function doActivate(): void
    {
        if ('after_switch_theme' === current_filter() && 'checking' === $this->compatibility->getStatus()) {
            return;
        }

        $this->compatibility->saveIssues(true);
        $this->application->userProfile()->dismissNotice('issues', true);

        if ('after_switch_theme' === current_filter()) {
            $this->log('Theming ' . $this->pluginNameAndVersion);
            $this->compatibility->run();
        } else {
            $this->compatibility->setStatus('activated');
        }
    }

    public function doUpgrade(string $currentVersion, string $appVersion): void
    {
        $this->application->userProfile()->dismissNotice('blockfrost', true);
        $this->application->userProfile()->dismissNotice('review', true);

        if ('' === $currentVersion) {
            $this->log(__('Creating initial pages', 'cardanopress'));
            $this->createPages();
        } elseif (version_compare($currentVersion, '0.29.0', '<')) {
            $this->updateOldPasswords();
        } elseif (version_compare($currentVersion, '1.20.0', '<')) {
            $this->protectLogs();
        }
    }

    public function updateOldPasswords(): void
    {
        $this->log(__('Checking for old user passwords', 'cardanopress'));

        foreach (get_users() as $user) {
            $userProfile = new Profile($user);
            $userId = $userProfile->getData('ID');

            if (! $userProfile->isConnected()) {
                /* translators: %s: ID */
                $this->log(sprintf(__('Skipped user %s', 'cardanopress'), $userId));
                continue;
            }

            $currentPassword = $userProfile->getData('user_pass');
            $stakeAddress = $userProfile->connectedStake();

            if (
                wp_check_password($userProfile->connectedWallet(), $currentPassword) ||
                wp_check_password($stakeAddress, $currentPassword)
            ) {
                $password = wp_hash_password($stakeAddress);

                // @phpstan-ignore identical.alwaysFalse (a plugin's own $wp_hasher can still return null)
                if (null === $password) {
                    /* translators: %s: ID */
                    $this->log(sprintf(__('Could not update user %s', 'cardanopress'), $userId), 'error');
                    continue;
                }

                wp_set_password($password, $userId);
                /* translators: %s: ID */
                $this->log(sprintf(__('Updated user %s', 'cardanopress'), $userId));
            } else {
                /* translators: %s: ID */
                $this->log(sprintf(__('Checked user %s', 'cardanopress'), $userId));
            }
        }
    }
}
