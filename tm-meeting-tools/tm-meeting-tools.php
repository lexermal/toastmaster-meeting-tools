<?php
/**
 * Plugin Name:       TM Meeting Tools
 * Description:       Toastmasters meeting agenda, timekeeper, Ah-Counter and feedback tools. Every action is also exposed through the WordPress Abilities API.
 * Version:           1.13.0
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            Malmo Toastmasters
 * License:           GPL-2.0-or-later
 * Text Domain:       tm-meeting-tools
 * Domain Path:       /languages
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

define( 'TMMT_VERSION', '1.13.0' );
define( 'TMMT_DB_VERSION', '18' );
define( 'TMMT_FILE', __FILE__ );
define( 'TMMT_DIR', plugin_dir_path( __FILE__ ) );
define( 'TMMT_URL', plugin_dir_url( __FILE__ ) );

require_once TMMT_DIR . 'includes/helpers.php';
require_once TMMT_DIR . 'includes/trait-tmmt-upgrade-steps.php';
require_once TMMT_DIR . 'includes/class-tmmt-install.php';
require_once TMMT_DIR . 'includes/class-tmmt-cron.php';
require_once TMMT_DIR . 'includes/class-tmmt-auth.php';
require_once TMMT_DIR . 'includes/class-tmmt-roles.php';
require_once TMMT_DIR . 'includes/class-tmmt-members.php';
require_once TMMT_DIR . 'includes/class-tmmt-board-roles.php';
require_once TMMT_DIR . 'includes/class-tmmt-meetings.php';
require_once TMMT_DIR . 'includes/class-tmmt-results.php';
require_once TMMT_DIR . 'includes/class-tmmt-ratings.php';
require_once TMMT_DIR . 'includes/class-tmmt-email-settings.php';
require_once TMMT_DIR . 'includes/class-tmmt-email-log.php';
require_once TMMT_DIR . 'includes/class-tmmt-email-queue.php';
require_once TMMT_DIR . 'includes/class-tmmt-requests.php';
require_once TMMT_DIR . 'includes/class-tmmt-sync.php';
require_once TMMT_DIR . 'includes/class-tmmt-pathways.php';
require_once TMMT_DIR . 'includes/class-tmmt-path-progress.php';
require_once TMMT_DIR . 'includes/class-tmmt-level-mails.php';
require_once TMMT_DIR . 'includes/class-tmmt-role-ladder.php';
require_once TMMT_DIR . 'includes/class-tmmt-resources.php';
require_once TMMT_DIR . 'includes/class-tmmt-recommend.php';
require_once TMMT_DIR . 'includes/class-tmmt-recommend-tips.php';
require_once TMMT_DIR . 'includes/class-tmmt-goals.php';
require_once TMMT_DIR . 'includes/class-tmmt-survey.php';
require_once TMMT_DIR . 'includes/class-tmmt-member-data.php';
require_once TMMT_DIR . 'includes/class-tmmt-summary-parts.php';
require_once TMMT_DIR . 'includes/class-tmmt-summary.php';
require_once TMMT_DIR . 'includes/class-tmmt-recommend-text.php';
require_once TMMT_DIR . 'includes/class-tmmt-personal-link.php';
require_once TMMT_DIR . 'includes/class-tmmt-mail-html.php';
require_once TMMT_DIR . 'includes/class-tmmt-take-role.php';
require_once TMMT_DIR . 'includes/class-tmmt-take-role-page.php';
require_once TMMT_DIR . 'includes/class-tmmt-recap-builder.php';
require_once TMMT_DIR . 'includes/class-tmmt-recap-next.php';
require_once TMMT_DIR . 'includes/class-tmmt-recap.php';
require_once TMMT_DIR . 'includes/class-tmmt-member-mails.php';
require_once TMMT_DIR . 'includes/class-tmmt-prep-templates.php';
require_once TMMT_DIR . 'includes/class-tmmt-prep-mails.php';
require_once TMMT_DIR . 'includes/class-tmmt-mentor-mails.php';
require_once TMMT_DIR . 'includes/class-tmmt-offboarding-settings.php';
require_once TMMT_DIR . 'includes/class-tmmt-offboarding-mails.php';
require_once TMMT_DIR . 'includes/class-tmmt-offboarding.php';
require_once TMMT_DIR . 'includes/class-tmmt-filler-chart.php';
require_once TMMT_DIR . 'includes/class-tmmt-progress-forms.php';
require_once TMMT_DIR . 'includes/class-tmmt-progress-export.php';
require_once TMMT_DIR . 'includes/class-tmmt-progress-next.php';
require_once TMMT_DIR . 'includes/class-tmmt-progress-sections.php';
require_once TMMT_DIR . 'includes/class-tmmt-progress-view.php';
require_once TMMT_DIR . 'includes/class-tmmt-progress-charts.php';
require_once TMMT_DIR . 'includes/class-tmmt-progress-meetings.php';
require_once TMMT_DIR . 'includes/class-tmmt-progress-mentees.php';
require_once TMMT_DIR . 'includes/class-tmmt-progress-survey.php';
require_once TMMT_DIR . 'includes/class-tmmt-progress-page.php';
require_once TMMT_DIR . 'includes/class-tmmt-schemas.php';
require_once TMMT_DIR . 'includes/class-tmmt-abilities.php';
require_once TMMT_DIR . 'includes/class-tmmt-frontend.php';
require_once TMMT_DIR . 'includes/class-tmmt-next-meeting-card.php';
require_once TMMT_DIR . 'includes/class-tmmt-upcoming-meetings.php';
// OPDS feed of the role holders' reports for e-ink readers; self-contained in includes/opds/.
require_once TMMT_DIR . 'includes/opds/class-tmmt-opds.php';
// The club's WhatsApp group: announcements, role polls and bookings from votes.
foreach ( array( 'client', 'queue', 'options', 'polls', 'schedule', 'webhook' ) as $tmmt_wa_part ) {
	require_once TMMT_DIR . "includes/whatsapp/class-tmmt-wa-$tmmt_wa_part.php";
}
require_once TMMT_DIR . 'includes/whatsapp/class-tmmt-wa.php';
require_once TMMT_DIR . 'includes/whatsapp/class-tmmt-wa-sync.php';
require_once TMMT_DIR . 'includes/whatsapp/class-tmmt-wa-fallback.php';
// Which meeting a speech goes to, and the speakers' order.
require_once TMMT_DIR . 'includes/speeches/class-tmmt-speeches.php';
require_once TMMT_DIR . 'includes/speeches/class-tmmt-speech-order.php';

if ( is_admin() ) {
	require_once TMMT_DIR . 'includes/class-tmmt-admin.php';
	require_once TMMT_DIR . 'includes/class-tmmt-admin-meetings.php';
	require_once TMMT_DIR . 'includes/class-tmmt-admin-reports.php';
	require_once TMMT_DIR . 'includes/class-tmmt-admin-members.php';
	require_once TMMT_DIR . 'includes/class-tmmt-admin-email.php';
	require_once TMMT_DIR . 'includes/class-tmmt-admin-prep.php';
	TMMT_Admin_Prep::init();
	require_once TMMT_DIR . 'includes/class-tmmt-admin-offboarding.php';
	require_once TMMT_DIR . 'includes/class-tmmt-admin-resources.php';
	require_once TMMT_DIR . 'includes/whatsapp/class-tmmt-admin-wa.php';
	require_once TMMT_DIR . 'includes/whatsapp/class-tmmt-admin-wa-settings.php';
	require_once TMMT_DIR . 'includes/speeches/class-tmmt-admin-speeches.php';
}

register_activation_hook( __FILE__, array( 'TMMT_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'TMMT_Cron', 'unschedule' ) );
register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( TMMT_WA_Schedule::HOOK );
	}
);

add_action( 'plugins_loaded', array( 'TMMT_Install', 'maybe_upgrade' ) );
add_action( 'init', 'tmmt_load_textdomain' );
add_action( 'init', array( 'TMMT_Meetings', 'reset_started' ) );
add_action( 'init', array( 'TMMT_Meetings', 'complete_finished' ) );
add_action( 'init', array( 'TMMT_Results', 'purge_old_feedback' ) );
TMMT_Cron::init();
TMMT_Abilities::init();
TMMT_Progress_Page::init();
TMMT_Take_Role_Page::init();
TMMT_Recap::init();
TMMT_Member_Mails::init();
TMMT_Prep_Mails::init();
TMMT_Mentor_Mails::init();
TMMT_Frontend::init();
TMMT_Next_Meeting_Card::init();
TMMT_Upcoming_Meetings::init();
TMMT_OPDS::init();
TMMT_WA_Polls::init();
TMMT_WA_Schedule::init();
TMMT_WA_Webhook::init();
TMMT_Speeches::init();
TMMT_Speech_Order::init();
if ( is_admin() ) {
	TMMT_Admin::init();
	TMMT_Admin_Meetings::init();
	TMMT_Admin_Reports::init();
	TMMT_Admin_Members::init();
	TMMT_Admin_Email::init();
	TMMT_Admin_Offboarding::init();
	TMMT_Admin_Resources::init();
	TMMT_Admin_WA::init();
	TMMT_Admin_WA_Settings::init();
	TMMT_Admin_Speeches::init();
}

/**
 * Loads translations.
 */
function tmmt_load_textdomain() {
	load_plugin_textdomain( 'tm-meeting-tools', false, dirname( plugin_basename( TMMT_FILE ) ) . '/languages' );
}
