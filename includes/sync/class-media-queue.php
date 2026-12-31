<?php
/** Bounded shared Action Scheduler image worker. @package Webkul\MagentoConnector */
namespace Webkul\MagentoConnector\Sync;
defined( 'ABSPATH' ) || exit;
final class Media_Queue {
	const HOOK = 'wkmc_media_step';
	const WATCHDOG = 'wkmc_media_watchdog';
	const GROUP = 'wkmc-media';
	public function register() {
		add_action( self::HOOK, array( Media_Sync::class, 'run' ), 10, 1 );
		add_action( self::WATCHDOG, array( $this, 'watchdog' ) );
		add_action( 'init', array( $this, 'ensure' ), 20 );
		add_action( 'action_scheduler_ensure_recurring_actions', array( $this, 'ensure' ) );
	}
	public function ensure() { if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::WATCHDOG, array(), self::GROUP ) ) { as_schedule_recurring_action( time() + 60, 60, self::WATCHDOG, array(), self::GROUP, true ); } }
	public static function schedule( $id ) { if ( function_exists( 'as_enqueue_async_action' ) ) { return as_enqueue_async_action( self::HOOK, array( (int) $id ), self::GROUP ); } return 0; }
	public function watchdog() {
		if ( get_option( 'wkmc_db_version' ) !== \Webkul\MagentoConnector\Migration\Schema_Upgrader::VERSION ) { return; }
		foreach ( ( new Media_Repository() )->active() as $id ) { if ( ! as_has_scheduled_action( self::HOOK, array( (int) $id ), self::GROUP ) ) { self::schedule( $id ); } }
	}
	public static function deactivate() { if ( function_exists( 'as_unschedule_all_actions' ) ) { as_unschedule_all_actions( self::HOOK, null, self::GROUP ); as_unschedule_all_actions( self::WATCHDOG, array(), self::GROUP ); } }
}
