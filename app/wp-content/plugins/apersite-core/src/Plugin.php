<?php

declare(strict_types=1);

namespace Apersite\Core;

use Apersite\Core\Admin\EditorialControls;
use Apersite\Core\Admin\MusicControls;
use Apersite\Core\Cli\CommentCommand;
use Apersite\Core\Cli\DemoCommand;
use Apersite\Core\Cli\FixtureCommand;
use Apersite\Core\Cli\MediaCommand;
use Apersite\Core\Cli\MusicCommand;
use Apersite\Core\Cli\SchemaCommand;
use Apersite\Core\Comments\CommentApi;
use Apersite\Core\Comments\CommentModel;
use Apersite\Core\Content\ContentModel;
use Apersite\Core\Content\MusicApi;
use Apersite\Core\Content\MusicLibrary;
use Apersite\Core\Media\MediaStorage;

final class Plugin
{
    public static function boot(): void
    {
        update_option('apersite_core_version', APERSITE_CORE_VERSION, false);

        add_action('init', array(ContentModel::class, 'register'));
        add_action('init', array(MusicLibrary::class, 'register'));
        add_action('init', array(CommentModel::class, 'register'));
        add_action('rest_api_init', array(CommentApi::class, 'registerRoutes'));
        add_action('rest_api_init', array(MusicApi::class, 'registerRoutes'));
        add_filter('wp_get_attachment_url', array(MediaStorage::class, 'filterAttachmentUrl'), 20, 2);
        EditorialControls::boot();
        MusicControls::boot();

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('aper schema', SchemaCommand::class);
            \WP_CLI::add_command('aper fixture', FixtureCommand::class);
            \WP_CLI::add_command('aper comments', CommentCommand::class);
            \WP_CLI::add_command('aper media', MediaCommand::class);
            \WP_CLI::add_command('aper music', MusicCommand::class);
            \WP_CLI::add_command('aper demo', DemoCommand::class);
        }
    }
}
