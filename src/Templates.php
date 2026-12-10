<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress;

use CardanoPress\Foundation\AbstractTemplates;
use CardanoPress\Traits\HasPageTemplates;
use WP_Post;

class Templates extends AbstractTemplates
{
    use HasPageTemplates;

    public const OVERRIDES_PREFIX = 'cardanopress/';

    protected function initialize(): void
    {
        $this->setPageTitlePrefix('CardanoPress:');
        $this->searchPageTemplates($this->path . 'page/*.php', self::OVERRIDES_PREFIX);
    }

    public function setupHooks(): void
    {
        parent::setupHooks();

        add_filter('theme_page_templates', [$this, 'mergePageTemplates']);
    }

    public function createPages(): void
    {
        $optionsValue = get_option(Admin::OPTION_KEY, []);

        foreach ($this->getPageTemplates() as $template => $name) {
            $title = substr($name, strlen($this->pageTitlePrefix) + 1);
            $page = sanitize_title($title);
            $slug = 'member_' . $page;

            if (! in_array($page, Admin::PAGES, true) || ! empty($optionsValue[$slug])) {
                continue;
            }

            $postId = $this->createPage($title, $template);

            if ($postId) {
                $optionsValue[$slug] = $postId;
                $currentTemplate = get_post_meta($postId, '_wp_page_template', true);

                if (in_array($currentTemplate, ['', 'default'], true)) {
                    update_post_meta($postId, '_wp_page_template', $template);
                }
            }
        }

        update_option(Admin::OPTION_KEY, $optionsValue);
    }

    protected function createPage(string $title, string $template): int
    {
        $found = get_page_by_path(sanitize_title($title));

        if (
            $found instanceof WP_Post && 'page' === $found->post_type && in_array(
                get_post_meta($found->ID, '_wp_page_template', true),
                ['', 'default', $template],
                true
            )
        ) {
            return $found->ID;
        }

        $post = wp_insert_post([
            'post_status' => 'publish',
            'post_type' => 'page',
            'post_title' => $title,
            'meta_input' => [
                '_wp_page_template' => $template,
            ],
        ]);

        return $post;
    }
}
