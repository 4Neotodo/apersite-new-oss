<?php
/**
 * Plugin Name:       Apersite Core
 * Description:       Site functionality boundary for apersite-new.
 * Version:           0.5.0
 * Requires at least: 7.0
 * Requires PHP:      8.3
 * Author:            Aper
 * License:           GPL-2.0-or-later
 * Text Domain:       apersite-core
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

define('APERSITE_CORE_VERSION', '0.5.0');
define('APERSITE_CORE_SCHEMA_VERSION', '1.0.0');
define('APERSITE_CORE_FILE', __FILE__);
define('APERSITE_CORE_DIR', plugin_dir_path(__FILE__));

require_once APERSITE_CORE_DIR . 'src/Support/Validator.php';
require_once APERSITE_CORE_DIR . 'src/Content/ContentModel.php';
require_once APERSITE_CORE_DIR . 'src/Content/HomeSelection.php';
require_once APERSITE_CORE_DIR . 'src/Content/MusicLibrary.php';
require_once APERSITE_CORE_DIR . 'src/Content/MusicApi.php';
require_once APERSITE_CORE_DIR . 'src/Content/MusicPackage.php';
require_once APERSITE_CORE_DIR . 'src/Admin/EditorialControls.php';
require_once APERSITE_CORE_DIR . 'src/Admin/MusicControls.php';
require_once APERSITE_CORE_DIR . 'src/Media/MediaStorageDriver.php';
require_once APERSITE_CORE_DIR . 'src/Media/LocalFilesystemDriver.php';
require_once APERSITE_CORE_DIR . 'src/Media/R2Driver.php';
require_once APERSITE_CORE_DIR . 'src/Media/InvalidMediaStorageDriver.php';
require_once APERSITE_CORE_DIR . 'src/Media/MediaStorage.php';
require_once APERSITE_CORE_DIR . 'src/Comments/CommentModel.php';
require_once APERSITE_CORE_DIR . 'src/Comments/CommentApi.php';
require_once APERSITE_CORE_DIR . 'src/Comments/CommentManager.php';
require_once APERSITE_CORE_DIR . 'src/Schema/Migrator.php';
require_once APERSITE_CORE_DIR . 'src/Fixtures/FixtureRepository.php';
require_once APERSITE_CORE_DIR . 'src/Demo/SampleImporter.php';
require_once APERSITE_CORE_DIR . 'src/Cli/SchemaCommand.php';
require_once APERSITE_CORE_DIR . 'src/Cli/FixtureCommand.php';
require_once APERSITE_CORE_DIR . 'src/Cli/CommentCommand.php';
require_once APERSITE_CORE_DIR . 'src/Cli/MediaCommand.php';
require_once APERSITE_CORE_DIR . 'src/Cli/MusicCommand.php';
require_once APERSITE_CORE_DIR . 'src/Cli/DemoCommand.php';
require_once APERSITE_CORE_DIR . 'src/Plugin.php';

register_activation_hook(__FILE__, array('Apersite\\Core\\Schema\\Migrator', 'activate'));
add_action('plugins_loaded', array('Apersite\\Core\\Plugin', 'boot'));
