<?php

/**
 * Registers native content, media, history and editing lock abilities.
 */

declare(strict_types=1);

namespace OnMyBehalf\Integrations;

use OnMyBehalf\Abilities\WordPress\CreatePost;
use OnMyBehalf\Abilities\WordPress\CreatePreviewLink;
use OnMyBehalf\Abilities\WordPress\GetMedia;
use OnMyBehalf\Abilities\WordPress\GetPostLock;
use OnMyBehalf\Abilities\WordPress\GetPostRevisions;
use OnMyBehalf\Abilities\WordPress\GetPosts;
use OnMyBehalf\Abilities\WordPress\RestorePostRevision;
use OnMyBehalf\Abilities\WordPress\SearchMedia;
use OnMyBehalf\Abilities\WordPress\SetPostLock;
use OnMyBehalf\Abilities\WordPress\TrashPost;
use OnMyBehalf\Abilities\WordPress\UntrashPost;
use OnMyBehalf\Abilities\WordPress\UpdateMedia;
use OnMyBehalf\Abilities\WordPress\UploadMedia;
use OnMyBehalf\Abilities\WordPress\UpdatePost;

defined('ABSPATH') || exit;

final class WordPress
{
    public function __construct()
    {
        add_action('wp_abilities_api_categories_init', [$this, 'registerCategory']);
        add_action('wp_abilities_api_init', [$this, 'registerAbilities']);
    }

    public function registerCategory(): void
    {
        wp_register_ability_category('on-my-behalf-wordpress', [
            'label' => __('WordPress', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Native WordPress content, history, media, and editing locks.',
                'on-my-behalf-mcp-access'
            ),
        ]);
    }

    public function registerAbilities(): void
    {
        new GetPosts();
        new GetPostLock();
        new SetPostLock();
        new CreatePost();
        new UpdatePost();
        new CreatePreviewLink();
        new TrashPost();
        new UntrashPost();
        new GetPostRevisions();
        new RestorePostRevision();
        new GetMedia();
        new SearchMedia();
        new UpdateMedia();
        new UploadMedia();
    }
}
