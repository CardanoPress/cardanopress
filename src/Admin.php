<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress;

use CardanoPress\Foundation\AbstractAdmin;

class Admin extends AbstractAdmin
{
    /** @var string[] */
    protected array $roles = array();

    public const OPTION_KEY = 'cardanopress';
    public const PAGES = [
        'dashboard',
        'collection',
        'payment',
        'delegation',
        'split',
    ];

    protected function initialize(): void
    {
        require_once plugin_dir_path(CARDANOPRESS_FILE) . 'class-tgm-plugin-activation.php';
    }

    public function setupHooks(): void
    {
        $this->settingsPage('CardanoPress');

        add_action('tgmpa_register', [$this, 'recommendPlugins']);
        add_action('init', function () {
            $this->chainProviderFields();
            $this->demeterFields();
            $this->blockfrostFields();
            $this->googleRecaptchaFields();
            $this->poolDelegationFields();
            $this->paymentAddressFields();
            $this->assetsPolicyFields();
            $this->memberPagesFields();
            $this->roles = $this->selectableRoles();
            $this->userAccessFields();
            $this->assetAccessFields();
            $this->managedRoleFields();
        });
    }

    /**
     * Neither select has a default: ThemePlate stores and reads a field's default in place of an empty
     * value, and an unset Chain Provider is how upgraded sites keep Blockfrost.
     */
    private function chainProviderFields(): void
    {
        $this->optionFields(__('Chain Provider', 'cardanopress'), [
            'data_prefix' => 'chain_',
            'description' => __('Where CardanoPress reads the Cardano blockchain.', 'cardanopress'),
            'context' => 'side',
            'fields' => [
                'provider' => [
                    'title' => __('Chain Provider', 'cardanopress'),
                    'description' => __(
                        'When unset, a site with a Blockfrost Project ID uses Blockfrost, and any other site uses Demeter.', // phpcs:ignore Generic.Files.LineLength.TooLong
                        'cardanopress'
                    ),
                    'type' => 'select',
                    'options' => [
                        'blockfrost' => 'Blockfrost',
                        'demeter' => 'Demeter',
                    ],
                    'none' => true,
                ],
                'testnet' => [
                    'title' => __('Testnet Network', 'cardanopress'),
                    'description' => __(
                        'The Network that testnet wallets query. When unset on Demeter, the Network of the single saved Demeter testnet API Key is used.', // phpcs:ignore Generic.Files.LineLength.TooLong
                        'cardanopress'
                    ),
                    'type' => 'select',
                    'options' => [
                        'preprod' => 'Preprod',
                        'preview' => 'Preview',
                    ],
                    'none' => true,
                ],
            ],
        ]);
    }

    private function demeterFields(): void
    {
        $this->optionFields(__('Demeter API Keys', 'cardanopress'), [
            'data_prefix' => 'demeter_',
            'description' => __(
                'Used while the Chain Provider is Demeter. Each key reads the Network it was created for.',
                'cardanopress'
            ),
            'context' => 'side',
            'fields' => [
                'api_key' => [
                    'type' => 'group',
                    'default' => [
                        'mainnet' => '',
                        'preprod' => '',
                        'preview' => '',
                    ],
                    'fields' => [
                        'mainnet' => [
                            'title' => __('Mainnet', 'cardanopress'),
                            'type' => 'text',
                        ],
                        'preprod' => [
                            'title' => __('Preprod', 'cardanopress'),
                            'type' => 'text',
                        ],
                        'preview' => [
                            'title' => __('Preview', 'cardanopress'),
                            'type' => 'text',
                        ],
                    ],
                ],
            ],
        ]);
    }

    private function blockfrostFields(): void
    {
        $this->optionFields(__('Blockfrost Project ID', 'cardanopress'), [
            'data_prefix' => 'blockfrost_',
            'description' => __('Used while the Chain Provider is Blockfrost.', 'cardanopress'),
            'context' => 'side',
            'fields' => [
                'project_id' => [
                    'type' => 'group',
                    'default' => [
                        'mainnet' => '',
                        'testnet' => '',
                    ],
                    'fields' => [
                        'mainnet' => [
                            'title' => __('Mainnet', 'cardanopress'),
                            'type' => 'text',
                        ],
                        'testnet' => [
                            'title' => __('Testnet', 'cardanopress'),
                            'description' => __('For networks preview and preprod', 'cardanopress'),
                            'type' => 'text',
                        ],
                    ],
                ],
            ],
        ]);
    }

    private function googleRecaptchaFields(): void
    {
        $this->optionFields(__('Recaptcha Keys', 'cardanopress'), [
            'data_prefix' => 'recaptcha_',
            'description' => __('Required for NFT payment page to reveal payment address.', 'cardanopress'),
            'context' => 'side',
            'fields' => [
                'key' => [
                    'type' => 'group',
                    'default' => [
                        'site' => '',
                        'secret' => '',
                    ],
                    'fields' => [
                        'site' => [
                            'title' => __('Site', 'cardanopress'),
                            'type' => 'text',
                        ],
                        'secret' => [
                            'title' => __('Secret', 'cardanopress'),
                            'type' => 'text',
                        ],
                    ],
                ],
            ],
        ]);
    }

    private function poolDelegationFields(): void
    {
        $this->optionFields(__('Delegation: Pool ID', 'cardanopress'), [
            'data_prefix' => 'delegation_',
            'description' => __(
                'Bech32 ID of the stake pool your delegation page will delegate to.',
                'cardanopress'
            ),
            'fields' => [
                'pool_id' => [
                    'type' => 'group',
                    'default' => [
                        'mainnet' => '',
                        'testnet' => '',
                    ],
                    'fields' => [
                        'mainnet' => [
                            'title' => __('Mainnet', 'cardanopress'),
                            'type' => 'text',
                        ],
                        'testnet' => [
                            'title' => __('Testnet', 'cardanopress'),
                            'description' => __('For networks preview and preprod', 'cardanopress'),
                            'type' => 'text',
                        ],
                    ],
                ],
            ],
        ]);
    }

    private function paymentAddressFields(): void
    {
        $this->optionFields(__('Payment Settings', 'cardanopress'), [
            'data_prefix' => 'payment_',
            'description' => __('Settings for the payment page.', 'cardanopress'),
            'fields' => [
                'amount' => [
                    'title' => __('Amount in ADA', 'cardanopress'),
                    'description' => __('Price for one NFT or item for sale.', 'cardanopress'),
                    'type' => 'number',
                    'default' => 1,
                    'options' => [
                        'min' => 0.1,
                        'step' => 0.1,
                    ],
                ],
                'address' => [
                    'title' => __('Wallet Address', 'cardanopress'),
                    'description' => __('Address to send funds to. E.g Minting address.', 'cardanopress'),
                    'type' => 'group',
                    'default' => [
                        'mainnet' => '',
                        'testnet' => '',
                    ],
                    'fields' => [
                        'mainnet' => [
                            'title' => __('Mainnet', 'cardanopress'),
                            'type' => 'text',
                        ],
                        'testnet' => [
                            'title' => __('Testnet', 'cardanopress'),
                            'description' => __('For networks preview and preprod', 'cardanopress'),
                            'type' => 'text',
                        ],
                    ],
                ],
                'split' => [
                    'title' => __('Stake pool fix fee in ADA for distribution to payment address.', 'cardanopress'),
                    'description' => __('Use for distribution of funds from a stake pool.', 'cardanopress'),
                    'type' => 'number',
                    'default' => 340,
                    'options' => [
                        'min' => 0.1,
                        'step' => 0.1,
                    ],
                ],
            ],
        ]);
    }

    private function assetsPolicyFields(): void
    {
        $this->optionFields(__('Policy IDs', 'cardanopress'), [
            'data_prefix' => 'policy_',
            'description' => __('Used for the NFT collection builder.', 'cardanopress'),
            'fields' => [
                'ids' => [
                    'type' => 'group',
                    'default' => [
                        [
                            'label' => '',
                            'value' => '',
                        ],
                    ],
                    'repeatable' => true,
                    'fields' => [
                        'label' => [
                            'type' => 'text',
                            'description' => __('Description of policy ID.', 'cardanopress'),
                            'title' => __('Label', 'cardanopress'),
                        ],
                        'value' => [
                            'title' => __('Value', 'cardanopress'),
                            'description' => __('Policy ID value.', 'cardanopress'),
                            'type' => 'text',
                        ],
                    ],
                ],
            ],
        ]);
    }

    private function memberPagesFields(): void
    {
        $this->optionFields(__('Member Pages', 'cardanopress'), [
            'data_prefix' => 'member_',
            'context' => 'side',
            'fields' => array_combine(
                self::PAGES,
                array_map(function ($page) {
                    return [
                        'type' => 'page',
                        'title' => ucfirst($page),
                        'none' => !in_array($page, ['dashboard', 'collection'], true),
                        'required' => in_array($page, ['dashboard', 'collection'], true),
                    ];
                }, self::PAGES),
            ),
        ]);
    }

    /** @return array<string, string> */
    private function selectableRoles(): array
    {
        $roles = wp_roles()->role_names;

        unset($roles['administrator']);

        // Applied on init at priority 10, so a callback has to be added before that: on init, at 9 or earlier.
        $selectable = apply_filters('cardanopress_selectable_roles', $roles);

        return is_array($selectable) ? $selectable : $roles;
    }

    /**
     * The roles a setting names that are missing from the selectable ones. Without its saved role in the list,
     * a single choice shows the first role, and the next save stores that one.
     *
     * @param mixed[] $saved
     * @return array<string, string>
     */
    private function missingRoles(array $saved): array
    {
        $registered = wp_roles()->role_names;
        $missing = [];

        foreach ($saved as $role) {
            if (! is_string($role) || '' === $role || isset($this->roles[$role])) {
                continue;
            }

            $missing[$role] = isset($registered[$role])
                /* translators: %s: the name of a role that is still on the site but not selectable */
                ? sprintf(__('%s (no longer offered)', 'cardanopress'), $registered[$role])
                /* translators: %s: the name of a role that was removed from the site */
                : sprintf(__('%s (no longer registered)', 'cardanopress'), $role);
        }

        return $missing;
    }

    /**
     * Read past getOption(), which would keep the values of this early read for the whole request.
     *
     * @return mixed[]
     */
    private function savedValues(string $key): array
    {
        $options = (array) get_option(self::OPTION_KEY, []);

        return (array) ($options[$key] ?? []);
    }

    private function userAccessFields(): void
    {
        $this->optionFields(__('Delegation User Access', 'cardanopress'), [
            'data_prefix' => 'ua_',
            'description' => __('Assigning a user role based on stake pool delegation settings.', 'cardanopress'),
            'context' => 'side',
            'fields' => [
                'required_epoch' => [
                    'type' => 'number',
                    'title' => __('Required Epoch', 'cardanopress'),
                    'description' => __('Minimum number of epochs required delegation.', 'cardanopress'),
                    'default' => 1,
                    'options' => [
                        'min' => 1,
                        'step' => 1,
                    ],
                ],
                'required_amount' => [
                    'type' => 'number',
                    'title' => __('Required Amount', 'cardanopress'),
                    'description' => __('Minimum delegation amount in ADA required.', 'cardanopress'),
                    'default' => 1,
                    'options' => [
                        'min' => 0.1,
                        'step' => 0.1,
                    ],
                ],
                'additional_role' => [
                    'type' => 'select',
                    'title' => __('Additional Role', 'cardanopress'),
                    'description' => __('Role that is assigned for meeting required delegation.', 'cardanopress'),
                    'options' => $this->roles + $this->missingRoles($this->savedValues('ua_additional_role')),
                ],
            ],
        ]);
    }

    private function assetAccessFields(): void
    {
        $this->optionFields(__('Asset Access', 'cardanopress'), [
            'data_prefix' => 'asset_',
            'description' => __('Assigning a user role based on NFTs in wallet.', 'cardanopress'),
            'fields' => [
                'access' => [
                    'type' => 'group',
                    'default' => [
                        [
                            'name' => '',
                            'id' => '',
                            'role' => '',
                        ],
                    ],
                    'repeatable' => true,
                    'fields' => [
                        'name' => [
                            'type' => 'text',
                            'description' => __('Name of the token.', 'cardanopress'),
                            'title' => __('Asset Name', 'cardanopress'),
                        ],
                        'id' => [
                            'type' => 'text',
                            'description' => __('Policy ID of the token.', 'cardanopress'),
                            'title' => __('Policy ID', 'cardanopress'),
                        ],
                        'role' => [
                            'type' => 'select',
                            'description' => __('Role to assign a user based token access.', 'cardanopress'),
                            'title' => __('Additional Role', 'cardanopress'),
                            'options' => $this->roles + $this->missingRoles(
                                array_column($this->savedValues('asset_access'), 'role')
                            ),
                        ],
                    ],
                ],
            ],
        ]);
    }

    private function managedRoleFields(): void
    {
        $this->optionFields(__('Managed Roles', 'cardanopress'), [
            'data_prefix' => 'managed_',
            'description' => __('Select roles to be removed every wallet connect.', 'cardanopress'),
            'context' => 'side',
            'fields' => [
                'roles' => [
                    'type' => 'select',
                    'default' => [],
                    // The box shows only four rows, so the missing roles come first.
                    'options' => $this->missingRoles($this->savedValues('managed_roles')) + $this->roles,
                    'multiple' => true,
                ],
            ],
        ]);
    }

    public function recommendPlugins(): void
    {
        $plugins = [
            [
                'name' => 'User Role Editor',
                'slug' => 'user-role-editor',
            ],
            [
                'name' => 'User Access Manager',
                'slug' => 'user-access-manager',
            ],
        ];

        $config = [
            'id' => 'cardanopress-tgmpa',
            'menu' => 'cardanopress-plugins',
            'parent_slug' => 'cardanopress',
            'dismissable' => true,
            'is_automatic' => true,
            'strings' => [
                'notice_can_install_required'     => _n_noop(
                    /* translators: 1: plugin name(s). */
                    'CardanoPress requires the following plugin: %1$s.',
                    'CardanoPress requires the following plugins: %1$s.',
                    'cardanopress'
                ),
                'notice_can_install_recommended'  => _n_noop(
                    /* translators: 1: plugin name(s). */
                    'CardanoPress recommends the following plugin: %1$s.',
                    'CardanoPress recommends the following plugins: %1$s.',
                    'cardanopress'
                ),
            ]
        ];

        tgmpa($plugins, $config);
    }
}
