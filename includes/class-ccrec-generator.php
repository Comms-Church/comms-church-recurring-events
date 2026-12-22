<?php
/**
 * CCREC_Generator — materialises a rule into real Events Calendar events.
 *
 * Design choice that shapes everything else: each occurrence is an ordinary,
 * independent TEC event, created through TEC's own ORM so the custom tables
 * (wp_tec_events / wp_tec_occurrences) stay consistent.
 *
 * The upside is what happens when this plugin goes away. Deactivate it and the church
 * still has N real events on their calendar — nothing collapses, nothing 404s. That is
 * the opposite of a licence-gated recurrence engine, where the dates vanish when the
 * licence lapses, and it is the whole point of this plugin.
 *
 * The parent event is itself the first occurrence, not a hidden template, so an event
 * with a repeat pattern still behaves like a normal event everywhere else in WordPress.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class CCREC_Generator {

    const PARENT_META = '_ccrec_parent';   // on a child: the parent post ID
    const DATE_META   = '_ccrec_date';     // on a child: its 'Y-m-d H:i:s' start
    const VIS_META    = '_ccrec_visibility'; // on a parent: who could see it when its dates were last updated

    /** True while this class changes dates itself, so its own saves and trashing aren't taken for staff's. */
    private static $working = false;

    public function __construct() {
        add_action( 'save_post_tribe_events', array( $this, 'on_save' ), 20, 3 );
        add_action( 'before_delete_post', array( $this, 'on_delete' ) );
        add_action( 'wp_trash_post', array( $this, 'on_trash' ) );
        add_action( 'untrashed_post', array( $this, 'on_untrash' ) );
        add_action( 'init', array( __CLASS__, 'upgrade' ), 99 );
        add_action( 'admin_notices', array( $this, 'sync_notice' ) );
    }

    /** After a save that changed the generated dates, say what changed. */
    public function sync_notice() {
        $key    = 'ccrec_sync_' . get_current_user_id();
        $result = get_transient( $key );
        if ( ! $result ) return;
        delete_transient( $key );

        $parts = array();
        if ( $result['created'] ) {
            $parts[] = sprintf( _n( '%d date added', '%d dates added', $result['created'], 'comms-church-recurring-events' ), $result['created'] );
        }
        if ( $result['trashed'] ) {
            $parts[] = sprintf( _n( '%d date moved to the Trash', '%d dates moved to the Trash', $result['trashed'], 'comms-church-recurring-events' ), $result['trashed'] );
        }
        echo '<div class="notice notice-info is-dismissible"><p>'
            . esc_html__( 'Repeat pattern updated:', 'comms-church-recurring-events' ) . ' ' . esc_html( implode( ', ', $parts ) ) . '.'
            . ( $result['trashed']
                ? ' <a href="' . esc_url( admin_url( 'edit.php?post_status=trash&post_type=tribe_events' ) ) . '">' . esc_html__( 'View Trash', 'comms-church-recurring-events' ) . '</a>'
                : '' )
            . '</p></div>';
    }

    // ---- hooks --------------------------------------------------------------

    public function on_save( $post_id, $post, $update ) {
        if ( self::$working ) return;
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) return;
        // Trashing a parent re-saves it after on_trash() has trashed its dates; syncing
        // then would find none and generate a fresh set straight into the Trash.
        if ( in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) ) return;

        // Children never spawn children.
        if ( get_post_meta( $post_id, self::PARENT_META, true ) ) return;

        self::update_visibility( $post_id );
        $rule   = CCREC_Rule::for_post( $post_id );
        $result = self::sync( $post_id, $rule );
        if ( $result['created'] || $result['trashed'] ) {
            set_transient( 'ccrec_sync_' . get_current_user_id(), $result, MINUTE_IN_SECONDS );
        }
    }

    /** Deleting a parent for good takes its generated dates with it. */
    public function on_delete( $post_id ) {
        if ( 'tribe_events' !== get_post_type( $post_id ) ) return;
        if ( get_post_meta( $post_id, self::PARENT_META, true ) ) {
            // One already in the Trash was dealt with when it went there.
            if ( 'trash' !== get_post_status( $post_id ) ) self::skip_date( $post_id, true );
            return;
        }
        $was = self::$working;
        self::$working = true;
        foreach ( self::children_of( $post_id, true ) as $child_id ) {   // trashed ones too
            wp_delete_post( $child_id, true );
        }
        self::$working = $was;
    }

    /** Trashing a parent trashes its dates too, so they don't linger on the calendar. */
    public function on_trash( $post_id ) {
        if ( 'tribe_events' !== get_post_type( $post_id ) ) return;
        if ( get_post_meta( $post_id, self::PARENT_META, true ) ) {
            self::skip_date( $post_id, true );
            return;
        }
        self::trash( self::children_of( $post_id ) );
    }

    /** Restoring one date from the Trash means it is wanted again. */
    public function on_untrash( $post_id ) {
        if ( 'tribe_events' !== get_post_type( $post_id ) ) return;
        if ( get_post_meta( $post_id, self::PARENT_META, true ) ) self::skip_date( $post_id, false );
    }

    /**
     * Remember that staff removed (or restored) one date, so the next save of the
     * original event doesn't put a cancelled date back on the calendar.
     */
    private static function skip_date( $child_id, $skip ) {
        if ( self::$working ) return;
        $parent_id = (int) get_post_meta( $child_id, self::PARENT_META, true );
        $day       = substr( (string) get_post_meta( $child_id, self::DATE_META, true ), 0, 10 );
        $rule      = CCREC_Rule::for_post( $parent_id );
        if ( ! $day || ! $rule->is_active() ) return;

        $rule->skip = $skip
            ? array_values( array_unique( array_merge( $rule->skip, array( $day ) ) ) )
            : array_values( array_diff( $rule->skip, array( $day ) ) );
        $rule->save_to( $parent_id );
    }

    /** @param int[] $ids dates to move to the Trash on the plugin's own account */
    private static function trash( array $ids ) {
        $was = self::$working;
        self::$working = true;
        foreach ( $ids as $id ) wp_trash_post( $id );
        self::$working = $was;
    }

    /** Move a parent's upcoming dates to the Trash. Past ones are history and stay. */
    public static function trash_upcoming( $parent_id ) {
        $now = self::now( self::timezone_of( $parent_id ) );
        self::trash( array_filter( self::children_of( $parent_id ), function ( $id ) use ( $now ) {
            return get_post_meta( $id, self::DATE_META, true ) >= $now;
        } ) );
    }

    public static function timezone_of( $post_id ) {
        return get_post_meta( $post_id, '_EventTimezone', true ) ?: wp_timezone_string();
    }

    /** The current wall-clock time where the event is, comparable to its stored dates. */
    public static function now( $tz ) {
        try {
            return ( new DateTimeImmutable( 'now', CCREC_Expander::timezone( $tz ) ) )->format( 'Y-m-d H:i:s' );
        } catch ( Exception $e ) {
            return current_time( 'mysql' );
        }
    }

    // ---- visibility ---------------------------------------------------------

    /** Who can see an event: its status, password, and "hide from event listings". */
    private static function visibility( $post_id ) {
        $post = get_post( $post_id );
        return array(
            // Scheduled: the dates wait as drafts. WordPress would publish them on the spot,
            // because they have no publish date of their own.
            'status'   => in_array( $post->post_status, array( 'publish', 'private', 'pending' ), true ) ? $post->post_status : 'draft',
            'password' => (string) $post->post_password,
            'hide'     => (string) get_post_meta( $post_id, '_EventHideFromUpcoming', true ),
        );
    }

    /**
     * Pass a change in who can see the original on to its dates.
     *
     * Only what changed is passed on, so a date staff unpublished or protected on its own
     * stays that way. Past dates are normally left alone, but private and password-protected
     * have to cover them too: they carry the same text.
     */
    private static function update_visibility( $parent_id ) {
        $open = array( 'status' => 'publish', 'password' => '', 'hide' => '' );
        $new  = self::visibility( $parent_id );
        $old  = get_post_meta( $parent_id, self::VIS_META, true );
        if ( $old === $new ) return;

        $children = self::children_of( $parent_id );
        if ( ! $children && ! CCREC_Rule::for_post( $parent_id )->is_active() ) return;   // not a repeating event
        update_post_meta( $parent_id, self::VIS_META, wp_slash( $new ) );

        // Dates made before this was recorded were always public.
        if ( ! is_array( $old ) ) $old = $open;
        $secret = function ( $v ) { return 'private' === $v['status'] || '' !== $v['password']; };
        $all    = $secret( $new ) || $secret( $old );
        $now    = self::now( self::timezone_of( $parent_id ) );

        foreach ( $children as $child_id ) {
            if ( ! $all && get_post_meta( $child_id, self::DATE_META, true ) < $now ) continue;

            $has    = self::visibility( $child_id );
            $change = array();
            foreach ( $new as $field => $value ) {
                if ( $value === $old[ $field ] || $value === $has[ $field ] ) continue;
                if ( $has[ $field ] === $old[ $field ] || $has[ $field ] === $open[ $field ] ) $change[ $field ] = $value;
            }
            self::set_visibility( $child_id, $change );
        }
    }

    /**
     * Written directly: wp_update_post() would run the save hooks while the original's form
     * is still in $_POST, and filter the date's text as if this user had written it.
     */
    private static function set_visibility( $post_id, array $change ) {
        global $wpdb;
        if ( isset( $change['hide'] ) ) {
            if ( '' === $change['hide'] ) delete_post_meta( $post_id, '_EventHideFromUpcoming' );
            else update_post_meta( $post_id, '_EventHideFromUpcoming', $change['hide'] );
        }

        $before = get_post( $post_id );
        $row    = array();
        if ( isset( $change['password'] ) ) $row['post_password'] = $change['password'];
        if ( isset( $change['status'] ) )   $row['post_status']   = $change['status'];
        if ( ! $row ) return;

        // A date created as a draft has no address yet.
        if ( 'publish' === ( $row['post_status'] ?? '' ) && '' === $before->post_name ) {
            $row['post_name'] = wp_unique_post_slug( sanitize_title( $before->post_title, $post_id ), $post_id, 'publish', $before->post_type, $before->post_parent );
        }
        $wpdb->update( $wpdb->posts, $row, array( 'ID' => $post_id ) );
        clean_post_cache( $post_id );
        if ( isset( $row['post_status'] ) ) {
            wp_transition_post_status( $row['post_status'], $before->post_status, get_post( $post_id ) );
        }
    }

    /** Once after updating: hide dates that earlier versions left public for a hidden event. */
    public static function upgrade() {
        if ( get_option( 'ccrec_data_version' ) ) return;
        update_option( 'ccrec_data_version', 1 );

        global $wpdb;
        $parents = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s",
            self::PARENT_META
        ) );
        foreach ( array_map( 'intval', $parents ) as $parent_id ) {
            $post = get_post( $parent_id );
            if ( $post && 'trash' !== $post->post_status ) self::update_visibility( $parent_id );
        }
    }

    // ---- sync ---------------------------------------------------------------

    /**
     * Bring the generated dates in line with the rule.
     *
     * Only future occurrences are touched. Past events are historical record — a church
     * that changes "every Tuesday" to "every Wednesday" in March must not have January's
     * events silently rewritten or deleted underneath them.
     *
     * Future dates the rule no longer wants go to the Trash, not straight to permanent
     * deletion — they may carry edits made to that one date, and a slip should be
     * recoverable.
     *
     * @return array{created:int,trashed:int,kept:int,ids:int[]} ids: the dates created
     */
    public static function sync( $parent_id, CCREC_Rule $rule ) {
        $result = array( 'created' => 0, 'trashed' => 0, 'kept' => 0, 'ids' => array() );

        $start = get_post_meta( $parent_id, '_EventStartDate', true );
        if ( ! $start ) return $result;

        $tz       = self::timezone_of( $parent_id );
        $now      = self::now( $tz );
        $wanted   = CCREC_Expander::expand( $rule, $start, $tz, $now );   // never backfills the past
        $existing = array();

        foreach ( self::children_of( $parent_id ) as $child_id ) {
            $existing[ get_post_meta( $child_id, self::DATE_META, true ) ] = $child_id;
        }

        // Remove future children the rule no longer asks for.
        foreach ( $existing as $date => $child_id ) {
            if ( $date < $now ) { $result['kept']++; continue; }   // history is not ours to edit
            if ( in_array( $date, $wanted, true ) ) { $result['kept']++; continue; }
            self::trash( array( $child_id ) );
            $result['trashed']++;
        }

        // Add the ones that are missing.
        $duration = self::duration_seconds( $parent_id );
        self::$working = true;
        foreach ( $wanted as $date ) {
            if ( isset( $existing[ $date ] ) ) continue;
            $child_id = self::create_child( $parent_id, $date, $duration, $tz );
            if ( ! $child_id ) continue;
            $result['created']++;
            $result['ids'][] = $child_id;
        }
        self::$working = false;

        return $result;
    }

    /** One generated occurrence, as a real TEC event. @return int its post ID, or 0 */
    private static function create_child( $parent_id, $start, $duration, $tz ) {
        $parent = get_post( $parent_id );
        if ( ! $parent ) return 0;
        $vis = self::visibility( $parent_id );

        try {
            $end = ( new DateTimeImmutable( $start, CCREC_Expander::timezone( $tz ) ) )
                ->modify( '+' . max( 300, (int) $duration ) . ' seconds' )
                ->format( 'Y-m-d H:i:s' );
        } catch ( Exception $e ) {
            return 0;
        }

        $created = tribe_events()->set_args( array(
            'title'      => $parent->post_title,
            'content'    => $parent->post_content,
            'excerpt'    => $parent->post_excerpt,
            'status'     => $vis['status'],
            'post_password' => $vis['password'],
            'start_date' => $start,
            'end_date'   => $end,
            'timezone'   => $tz,
        ) )->create();

        $child_id = ( $created instanceof WP_Post ) ? $created->ID : ( is_numeric( $created ) ? (int) $created : 0 );
        if ( ! $child_id ) return 0;

        update_post_meta( $child_id, self::PARENT_META, (int) $parent_id );
        update_post_meta( $child_id, self::DATE_META, $start );

        self::copy_taxonomies( $parent_id, $child_id );
        self::copy_linked_posts( $parent_id, $child_id );

        return $child_id;
    }

    /** Categories and tags carry over, or filtered calendars miss the occurrences. */
    private static function copy_taxonomies( $from, $to ) {
        foreach ( array( 'tribe_events_cat', 'post_tag' ) as $tax ) {
            if ( ! taxonomy_exists( $tax ) ) continue;
            $terms = wp_get_object_terms( $from, $tax, array( 'fields' => 'ids' ) );
            if ( ! is_wp_error( $terms ) && $terms ) {
                wp_set_object_terms( $to, $terms, $tax );
            }
        }
    }

    /** Venue, organiser, cost, all-day and hidden flags, and the URL/image a visitor would expect. */
    private static function copy_linked_posts( $from, $to ) {
        $keys = array( '_EventVenueID', '_EventOrganizerID', '_EventCost', '_EventCurrencySymbol', '_EventURL', '_thumbnail_id', '_EventAllDay', '_EventHideFromUpcoming' );
        foreach ( $keys as $key ) {
            $val = get_post_meta( $from, $key, true );
            if ( '' !== $val && null !== $val ) {
                update_post_meta( $to, $key, $val );
            }
        }
    }

    private static function duration_seconds( $post_id ) {
        $d = (int) get_post_meta( $post_id, '_EventDuration', true );
        if ( $d > 0 ) return $d;

        $s = get_post_meta( $post_id, '_EventStartDate', true );
        $e = get_post_meta( $post_id, '_EventEndDate', true );
        if ( $s && $e ) {
            $diff = strtotime( $e ) - strtotime( $s );
            if ( $diff > 0 ) return $diff;
        }
        return HOUR_IN_SECONDS;
    }

    // ---- queries ------------------------------------------------------------

    /**
     * @param bool $include_trash Trashed dates are normally not "ours" any more: a
     *                            rule that wants that date again creates a fresh one.
     * @return int[] child post IDs
     *
     * Queried straight from postmeta rather than through get_posts(). With TEC 6's
     * custom tables active, an event query returns *provisional* occurrence IDs
     * (10000001, 10000002, …) rather than real post IDs — harmless when every event has
     * one occurrence, but silently wrong for recurring events, which is precisely the
     * case this plugin exists for. Writing meta against a provisional ID lands nowhere.
     */
    public static function children_of( $parent_id, $include_trash = false ) {
        global $wpdb;
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT pm.post_id
               FROM {$wpdb->postmeta} pm
               INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
              WHERE pm.meta_key = %s
                AND pm.meta_value = %d
                AND p.post_type = 'tribe_events'"
                . ( $include_trash ? '' : " AND p.post_status <> 'trash'" ),
            self::PARENT_META,
            (int) $parent_id
        ) );
        return array_map( 'intval', (array) $ids );
    }

    public static function count_children( $parent_id ) {
        return count( self::children_of( $parent_id ) );
    }
}
