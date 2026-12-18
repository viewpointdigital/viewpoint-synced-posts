<?php
/**
 * Register admin settings and actions.
 *
 * @package Viewpoint/ViewpointSyncedPosts
 */

namespace Viewpoint\ViewpointSyncedPosts;

use Viewpoint\Utilities\Logger;
use Viewpoint\Utilities\Settings;

/**
 * Register admin page.
 */
class Admin {
	/**
	 * Settings page.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Status message from the last sync run in this request.
	 *
	 * @var string
	 */
	private string $statusMessage = '';

	/**
	 * Init.
	 *
	 * @param string $name Namespace.
	 * @param string $label Label.
	 * @param Sync   $sync Sync.
	 * @param bool   $debug Debug.
	 */
	public function __construct( public string $name, public string $label, private Sync $sync, private bool $debug = false ) {
		if ( ! function_exists( 'acf_add_options_page' ) ) {
			return;
		}
		$this->init_settings();
		$this->init_sync_triggers();
	}

	/**
	 * Initialize plugin settings.
	 *
	 * @return void
	 */
	private function init_settings() {
		// Add ACF settings page, json load and save points.
		$this->settings = new Settings(
			slug: sanitize_title( $this->name ),
			name: ucwords( $this->label ) . ' ' . __( 'Settings' ),
			capability: 'manage_options',
		);

		// Add manual sync button.
		$this->settings->addMetabox( $this->settings->slug, $this->settings->name, [ $this, 'render_sync_button' ] );

		// Add custom sync fields to settings page.
		if ( apply_filters( 'viewpoint_init_settings_fields', true, $this ) ) {
			add_action(
				'acf/init',
				[ $this, 'init_acf_fields' ]
			);
		}
		do_action( 'viewpoint_custom_settings_fields', $this );

		// Clear action scheduler when settings are updated.
		add_action(
			'acf/options_page/save',
			function ( $post_id, $menu_slug ) {
				if ( sanitize_title( $this->name ) === $menu_slug ) {
					as_unschedule_all_actions( 'viewpoint_' . sanitize_title( $this->name ) );
				}
			},
			10,
			2
		);
	}

	/**
	 * Initialize sync triggers.
	 *
	 * @return void
	 */
	public function init_sync_triggers() {
		// Do this action to sync.
		add_action(
			'viewpoint_' . sanitize_title( $this->name ),
			function () {
				$syncTask      = $this->sync->start_sync_task();
				$statusMessage = $this->status_message( $syncTask->status );
				$this->statusMessage = $statusMessage;
				$this->settings->renderNotice( '<p>' . $statusMessage . '</p>' );
				if ( $this->debug ) {
					Logger::log( $statusMessage );
				}
			}
		);

		add_action( 'admin_post_' . $this->sync_action(), [ $this, 'manual_sync' ] );
		add_action( 'admin_init', [ $this, 'show_sync_notice' ] );

		/*
		 * Schedule the recurring sync the way Action Scheduler recommends: check daily from its
		 * action_scheduler_ensure_recurring_actions hook (AS 3.9.3+), plus on admin page loads so the
		 * first schedule, or one cleared by saving settings, is created straight away. Checking on
		 * every front-end request can add a duplicate schedule, because AS marks a recurring action
		 * complete before scheduling its next instance.
		 */
		add_action( 'action_scheduler_ensure_recurring_actions', [ $this, 'schedule_sync' ] );
		add_action( 'admin_init', [ $this, 'schedule_sync' ] );
	}

	/**
	 * Schedule the recurring sync if it isn't scheduled, and collapse any duplicate schedules to one.
	 *
	 * @return void
	 */
	public function schedule_sync() {
		$hook    = 'viewpoint_' . sanitize_title( $this->name );
		$pending = as_get_scheduled_actions(
			[
				'hook'     => $hook,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 2,
			],
			'ids'
		);
		if ( count( $pending ) > 1 ) {
			as_unschedule_all_actions( $hook );
		}

		if ( ! as_has_scheduled_action( $hook ) ) {
			as_schedule_recurring_action(
				time(),
				$this->get_schedule_interval(),
				$hook,
				array(),
				'',
				true
			);
		}
	}

	/**
	 * Get the sync interval in seconds.
	 *
	 * Falls back to a default when no schedule is saved. An empty interval makes Action Scheduler
	 * schedule a single action instead of a recurring one, which re-runs the sync on every queue run.
	 *
	 * @return int
	 */
	public function get_schedule_interval() {
		$minutes = (int) get_field( sanitize_title( $this->name ) . '_schedule', 'option' );
		$minutes = (int) apply_filters( 'viewpoint_sync_schedule', $minutes, $this );
		if ( $minutes < 1 ) {
			$minutes = (int) apply_filters( 'viewpoint_default_sync_schedule', 60, $this );
		}
		return max( 1, $minutes ) * MINUTE_IN_SECONDS;
	}

	/**
	 * Trigger manual sync from the sync button's form, posted to admin-post.php.
	 *
	 * Redirects back to the settings page afterwards, so reloading it doesn't run the sync again.
	 *
	 * @return void
	 */
	public function manual_sync() {
		check_admin_referer( $this->sync_action() );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to access this part of the site' ) );
		}
		do_action( 'viewpoint_' . sanitize_title( $this->name ) );

		// Show the status message on the settings page after the redirect.
		set_transient( $this->sync_notice_key(), $this->statusMessage, MINUTE_IN_SECONDS );
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'options-general.php?page=' . sanitize_title( $this->name ) ) );
		exit;
	}

	/**
	 * Show the status message saved by a manual sync, once.
	 *
	 * @return void
	 */
	public function show_sync_notice() {
		$statusMessage = get_transient( $this->sync_notice_key() );
		if ( $statusMessage ) {
			delete_transient( $this->sync_notice_key() );
			$this->settings->renderNotice( '<p>' . $statusMessage . '</p>' );
		}
	}

	/**
	 * The admin-post.php action and nonce action for the manual sync.
	 *
	 * @return string
	 */
	private function sync_action() {
		return 'viewpoint_sync_' . sanitize_title( $this->name );
	}

	/**
	 * Transient key for the current user's manual sync status message.
	 *
	 * @return string
	 */
	private function sync_notice_key() {
		return $this->sync_action() . '_notice_' . get_current_user_id();
	}

	/**
	 * Render the sync button and instructions.
	 *
	 * The metabox sits inside the ACF options page form, and forms can't be nested, so the button
	 * submits a separate form printed in the admin footer (see render_sync_form()).
	 *
	 * @return void
	 */
	public function render_sync_button() {
		add_action( 'admin_footer', [ $this, 'render_sync_form' ] );
		?>
		<p><?php esc_html_e( 'Running the sync may overwrite data in the database. Please ensure you have a database backup available before running the sync.' ); ?></p>
		<button type="submit" form="<?php echo esc_attr( $this->sync_action() ); ?>" class="button button-primary button-large">
			<?php
			printf(
				/* translators: %s: Button label. */
				esc_html__( 'Run %s', 'viewpoint' ),
				esc_html( ucwords( $this->label ) )
			);
			?>
		</button>
		<?php
	}

	/**
	 * Render the manual sync form, outside the ACF options page form.
	 *
	 * @return void
	 */
	public function render_sync_form() {
		?>
		<form id="<?php echo esc_attr( $this->sync_action() ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $this->sync_action() ); ?>">
			<?php wp_nonce_field( $this->sync_action() ); ?>
		</form>
		<?php
	}

	/**
	 * Format status message.
	 *
	 * @param array $status Status counts.
	 * @return string
	 */
	private function status_message( $status ) {
		return wp_kses_post( sprintf( '%d posts queued for creation, %d posts queued for update, %d posts queued for deletion, %d posts skipped. Check <a href="%s">Scheduled Actions</a> to monitor status.', $status['created'], $status['updated'], $status['deleted'], $status['skipped'], '/wp-admin/tools.php?page=action-scheduler' ) );
	}

	/**
	 * Initialize ACF settings field group.
	 *
	 * @return void
	 */
	public function init_acf_fields() {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}

		acf_add_local_field_group(
			array(
				'key'      => 'group_' . sanitize_title( $this->name ),
				'title'    => 'Options: ' . $this->label,
				'fields'   => array(
					array(
						'key'           => 'field_schedule_' . sanitize_title( $this->name ),
						'label'         => 'Schedule',
						'name'          => sanitize_title( $this->name ) . '_schedule',
						'type'          => 'number',
						'instructions'  => __( 'How often to run the sync in the background. Time in minutes.', 'viewpoint' ),
						'required'      => 1,
						'default_value' => 60,
						'step'          => 1,
					),
					array(
						'key'                => 'field_debug_' . sanitize_title( $this->name ),
						'label'              => 'Debug',
						'name'               => sanitize_title( $this->name ) . '_debug',
						'aria-label'         => '',
						'type'               => 'true_false',
						'instructions'       => '',
						'required'           => 0,
						'conditional_logic'  => 0,
						'wrapper'            => array(
							'width' => '',
							'class' => '',
							'id'    => '',
						),
						'acfbs_allow_search' => 0,
						'message'            => __( 'Debugging will show hidden post types and taxonomies, skip transient cache of api responses, and log sync and api actions to Query Monitor output.', 'viewpoint' ),
						'default_value'      => 0,
						'ui'                 => 1,
						'ui_on_text'         => '',
						'ui_off_text'        => '',
					),
				),
				'location' => array(
					array(
						array(
							'param'    => 'options_page',
							'operator' => '==',
							'value'    => sanitize_title( $this->name ),
						),
					),
				),
				'position' => 'acf_after_title',
				'style'    => 'seamless',
			)
		);
	}
}