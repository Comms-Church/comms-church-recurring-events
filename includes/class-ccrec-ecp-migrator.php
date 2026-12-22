<?php
/**
 * CCREC_ECP_Migrator — convert Events Calendar Pro recurrence rules into generated dates.
 *
 * The premise: ECP's `_EventRecurrence` meta is the source of truth for a repeating
 * event, whether or not ECP has materialised it. Read that rule, translate it, and let
 * CCREC_Generator produce real standalone events. Afterwards the calendar no longer
 * needs Pro.
 *
 * Two rules this code follows without exception:
 *
 * 1. **Dry run first.** Nothing is written until someone has seen what would happen.
 *    Migration touches a church's live calendar; a surprise is unacceptable.
 *
 * 2. **Refuse rather than approximate.** Any ECP pattern this can't represent exactly
 *    (yearly, nth-weekday-of-month with an explicit ordinal, multi-rule stacks) is
 *    reported as unsupported and left alone. A calendar that is quietly wrong is worse
 *    than one that still needs Pro.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class CCREC_ECP_Migrator {

    const ECP_META    = '_EventRecurrence';
    /** Kept on migrated events so a rerun is idempotent and the original is auditable. */
    const BACKUP_META = '_ccrec_migrated_from_ecp';

    /**
     * ECP numbers weekdays ISO-style: 1 = Monday … 7 = Sunday.
     * (Verified in ECP's Recurrence/Meta.php, which indexes a Monday-first array
     * with [$day - 1].) CCREC uses PHP's `w`: 0 = Sunday … 6 = Saturday.
     */
    private static function iso_to_w( $iso ) {
        $iso = (int) $iso;
        if ( $iso < 1 || $iso > 7 ) return null;
        return 7 === $iso ? 0 : $iso;
    }

    // ---- discovery ----------------------------------------------------------

    /**
     * @return int[] real event post IDs carrying an ECP recurrence rule
     *
     * Deliberately a direct postmeta query. With TEC 6 custom tables active, a normal
     * event query hands back *provisional* occurrence IDs (10000001, …) rather than post
     * IDs. Migrating against those writes meta nowhere, leaves the ECP rule in place, and
     * produces a pile of orphaned events — which is exactly what happened the first time
     * this was run against real ECP data.
     */
    public static function find_candidates() {
        global $wpdb;

        /* Two meta keys, deliberately. Migrating with "detach" removes the ECP rule, so
           an already-migrated event would vanish from this list — taking its Roll back
           button with it. Including the backup key keeps migrated events visible and
           reversible, which is the whole point of keeping a backup. */
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT pm.post_id
               FROM {$wpdb->postmeta} pm
               INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
              WHERE pm.meta_key IN ( %s, %s )
                AND p.post_type = 'tribe_events'
                AND p.post_status != 'trash'
              ORDER BY pm.post_id",
            self::ECP_META,
            self::BACKUP_META
        ) );
        return array_map( 'intval', (array) $ids );
    }

    /**
     * What migration would do, without doing it.
     *
     * @return array[] one row per candidate: id, title, ecp (summary), status, rule, note
     */
    public static function preview() {
        $rows = array();

        foreach ( self::find_candidates() as $id ) {
            $backup = get_post_meta( $id, self::BACKUP_META, true );
            $raw    = get_post_meta( $id, self::ECP_META, true );

            /* A migrated-and-detached event has no live ECP rule left. Describe it from
               the backup so the row still shows what it came from. */
            if ( ! $raw && $backup ) $raw = $backup;

            $conv = self::plan( $id, $raw );

            $row = array(
                'id'     => $id,
                'title'  => get_the_title( $id ),
                'start'  => get_post_meta( $id, '_EventStartDate', true ),
                'ecp'    => self::describe_ecp( $raw ),
                'status' => $conv['ok'] ? 'ready' : 'unsupported',
                'note'   => $conv['note'],
                'rule'   => $conv['rule'],
                'dates'  => $conv['dates'],
            );

            if ( $backup ) {
                $row['status'] = 'already migrated';
                $row['note']   = trim( sprintf(
                    /* translators: %d: number of generated dates */
                    _n( '%d date generated.', '%d dates generated.', CCREC_Generator::count_children( $id ), 'comms-church-recurring-events' ),
                    CCREC_Generator::count_children( $id )
                ) . ' ' . self::flaws_from_0_2( $id, $raw ) );
                $row['dates'] = array();
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * What version 0.2.0 may have got wrong when it migrated this event. It stopped three
     * years after an event's first date, dropped Pro's skipped dates, and added one date too
     * many to "after N times". It reported success each time, so this is where they find out.
     */
    private static function flaws_from_0_2( $post_id, $raw ) {
        $was   = self::convert( $raw, $post_id );
        $rule  = CCREC_Rule::for_post( $post_id );
        $flaws = array();
        if ( ! $rule->is_active() ) return '';

        if ( ! $was['ok'] ) {
            $flaws[] = $was['note'];
        } else {
            if ( 'never' === $was['rule']->ends && 'count' === $rule->ends && CCREC_Rule::MAX_OCCURRENCES === $rule->count ) {
                $flaws[] = __( 'Pro had no end date here, but dates may stop early. Edit the event, set Ends to "No end date", and update it.', 'comms-church-recurring-events' );
            }
            if ( 'count' === $was['rule']->ends && 'count' === $rule->ends && $rule->count === $was['rule']->count + 1 ) {
                $flaws[] = __( 'It may have one date too many at the end.', 'comms-church-recurring-events' );
            }
            $now  = CCREC_Generator::now( CCREC_Generator::timezone_of( $post_id ) );
            $back = array();
            foreach ( CCREC_Generator::children_of( $post_id ) as $child_id ) {
                $date = (string) get_post_meta( $child_id, CCREC_Generator::DATE_META, true );
                if ( $date >= $now && in_array( substr( $date, 0, 10 ), $was['rule']->skip, true ) ) {
                    $back[] = date_i18n( 'M j, Y', strtotime( $date ) );
                }
            }
            if ( $back ) {
                $flaws[] = sprintf(
                    /* translators: %s: list of dates */
                    __( 'Pro skipped these dates, but they are on the calendar: %s.', 'comms-church-recurring-events' ),
                    implode( '; ', $back )
                );
            }
        }
        return $flaws ? __( 'Check this one:', 'comms-church-recurring-events' ) . ' ' . implode( ' ', $flaws ) : '';
    }

    // ---- translation --------------------------------------------------------

    /**
     * convert(), plus the dates it comes to for this event. Not ok when there are none:
     * migrating then would take the Pro rule away and put nothing in its place.
     *
     * @return array{ok:bool,rule:CCREC_Rule|null,note:string,dates:string[]}
     */
    private static function plan( $post_id, $raw ) {
        $conv = self::convert( $raw, $post_id ) + array( 'dates' => array() );
        if ( ! $conv['ok'] ) return $conv;

        $rule  = $conv['rule'];
        $start = get_post_meta( $post_id, '_EventStartDate', true );
        $tz    = CCREC_Generator::timezone_of( $post_id );
        $dates = $start ? CCREC_Expander::expand( $rule, $start, $tz, CCREC_Generator::now( $tz ) ) : array();

        if ( ! $dates ) {
            return array(
                'ok'    => false,
                'rule'  => null,
                'dates' => array(),
                'note'  => __( 'No upcoming dates to create, so there is nothing to migrate.', 'comms-church-recurring-events' ),
            );
        }
        $conv['dates'] = $dates;

        // Say so when the rule carries on past what we generate.
        $last = substr( end( $dates ), 0, 10 );
        if ( 'never' === $rule->ends ) {
            $conv['note'] = trim( sprintf(
                /* translators: %s: date */
                __( 'No end date in Pro. Dates are created through %s; update the event later to add more.', 'comms-church-recurring-events' ),
                $last
            ) . ' ' . $conv['note'] );
        } elseif ( count( $dates ) >= CCREC_Rule::MAX_OCCURRENCES || self::outlasts( $rule, $start, $tz, $last ) ) {
            $conv['note'] = trim( sprintf(
                /* translators: %s: date */
                __( 'Dates are created through %s for now, though the pattern runs longer. Update the event later to add the rest.', 'comms-church-recurring-events' ),
                $last
            ) . ' ' . $conv['note'] );
        }
        return $conv;
    }

    /** Does the pattern have dates after $last, the last one we would create? */
    private static function outlasts( CCREC_Rule $rule, $start, $tz, $last ) {
        return (bool) CCREC_Expander::expand( $rule, $start, $tz, $last . ' 23:59:59' );
    }

    /**
     * ECP rule array -> CCREC_Rule.
     *
     * @param int $post_id the event, to compare a rule's own start time and length against
     * @return array{ok:bool,rule:CCREC_Rule|null,note:string}
     */
    public static function convert( $ecp, $post_id = 0 ) {
        $fail = function ( $note ) { return array( 'ok' => false, 'rule' => null, 'note' => $note ); };

        if ( ! is_array( $ecp ) || empty( $ecp['rules'] ) || ! is_array( $ecp['rules'] ) ) {
            return $fail( __( 'No readable recurrence rule.', 'comms-church-recurring-events' ) );
        }

        /* ECP allows several stacked rules on one event. Collapsing them into a single
           pattern would change the dates, so decline instead of guessing. */
        if ( count( $ecp['rules'] ) > 1 ) {
            return $fail( sprintf(
                __( 'Uses %d stacked recurrence rules — migrate this one by hand.', 'comms-church-recurring-events' ),
                count( $ecp['rules'] )
            ) );
        }

        $r      = $ecp['rules'][0];
        $type   = isset( $r['type'] ) ? (string) $r['type'] : '';
        $custom = isset( $r['custom'] ) && is_array( $r['custom'] ) ? $r['custom'] : array();

        if ( ! self::keeps_event_time( $r, $custom, $post_id ) ) {
            return $fail( __( 'Repeats at a different time or length than the event itself — set this one by hand.', 'comms-church-recurring-events' ) );
        }

        $freq         = '';
        $interval     = 1;
        $weekdays     = array();
        $monthly_mode = 'date';

        switch ( $type ) {
            case 'Every Day':   $freq = 'daily';   break;
            case 'Every Week':  $freq = 'weekly';  break;
            case 'Every Month': $freq = 'monthly'; break;
            case 'Every Year':
                return $fail( __( 'Yearly repeats are not supported.', 'comms-church-recurring-events' ) );

            case 'Custom':
                $ctype    = isset( $custom['type'] ) ? (string) $custom['type'] : '';
                $interval = max( 1, (int) ( $custom['interval'] ?? 1 ) );

                switch ( $ctype ) {
                    case 'Daily':   $freq = 'daily';   break;
                    case 'Weekly':
                        $freq = 'weekly';
                        $days = $custom['week']['day'] ?? array();
                        foreach ( (array) $days as $d ) {
                            $w = self::iso_to_w( $d );
                            if ( null !== $w ) $weekdays[] = $w;
                        }
                        break;
                    case 'Monthly':
                        $freq  = 'monthly';
                        $month = $custom['month'] ?? array();
                        /* ECP can target "the 3rd Tuesday" via number/day. CCREC only
                           reproduces the seed event's own position, so anything that
                           deviates from that would silently move the dates. */
                        if ( ! empty( $month['number'] ) || ! empty( $month['day'] ) ) {
                            $monthly_mode = 'weekday';
                            return array(
                                'ok'   => false,
                                'rule' => null,
                                'note' => __( 'Monthly by a specific weekday position (e.g. "3rd Tuesday") — check the date, then set it by hand.', 'comms-church-recurring-events' ),
                            );
                        }
                        $monthly_mode = 'date';
                        break;
                    case 'Yearly':
                        return $fail( __( 'Yearly repeats are not supported.', 'comms-church-recurring-events' ) );
                    default:
                        return $fail( sprintf( __( 'Unrecognised custom type "%s".', 'comms-church-recurring-events' ), $ctype ) );
                }
                break;

            default:
                return $fail( sprintf( __( 'Unrecognised recurrence type "%s".', 'comms-church-recurring-events' ), $type ) );
        }

        // End condition.
        $end_type = isset( $r['end-type'] ) ? (string) $r['end-type'] : 'Never';
        $ends     = 'count';
        $count    = 12;
        $until    = '';

        if ( 'After' === $end_type ) {
            /* Pro counts the event itself as the first time; we count the dates after it. */
            $count = (int) ( $r['end-count'] ?? 0 ) - 1;
            if ( $count < 1 ) {
                return $fail( __( 'Pro has this happening only once, so there is nothing to migrate.', 'comms-church-recurring-events' ) );
            }
            if ( $count > CCREC_Rule::MAX_OCCURRENCES ) {
                return $fail( sprintf(
                    /* translators: %d: number of times */
                    __( 'Ends after %d times, more than this plugin counts. In Pro, change it to end on a date, then migrate.', 'comms-church-recurring-events' ),
                    $count + 1
                ) );
            }
            /* When the event isn't on one of its own weekdays, Pro's count is ambiguous. */
            $start = $post_id ? get_post_meta( $post_id, '_EventStartDate', true ) : '';
            if ( $weekdays && $start && ! in_array( (int) gmdate( 'w', strtotime( $start . ' UTC' ) ), $weekdays, true ) ) {
                return $fail( __( 'The event itself is not on one of the weekdays it repeats on — set this one by hand.', 'comms-church-recurring-events' ) );
            }
            $ends = 'count';
        } elseif ( 'On' === $end_type ) {
            $ends  = 'until';
            $until = CCREC_Rule::sanitize_date( substr( (string) ( $r['end'] ?? '' ), 0, 10 ) );
            if ( ! $until ) return $fail( __( 'Ends on a date, but the date is unreadable.', 'comms-church-recurring-events' ) );
        } else {
            $ends = 'never';   // as far ahead as we generate; plan() tells them how far that is
        }

        /* ECP exclusions -> skip dates, where they're plain dates. Pro can also exclude a
           whole pattern ("not the first Sunday"). Dropping one would put cancelled dates
           back on the calendar, so anything but a plain date is declined. */
        $skip = array();
        foreach ( (array) ( $ecp['exclusions'] ?? array() ) as $ex ) {
            if ( is_array( $ex ) ) {
                $xtype = 'Custom' === ( $ex['type'] ?? '' ) ? ( $ex['custom']['type'] ?? '' ) : ( $ex['type'] ?? '' );
                if ( in_array( $xtype, array( '', 'None' ), true ) && empty( $ex['custom']['date'] ) ) continue;   // left blank in Pro
                if ( ! in_array( $xtype, array( '', 'Date' ), true ) ) {
                    return $fail( __( 'Skips dates by a pattern, not one by one — set this one by hand.', 'comms-church-recurring-events' ) );
                }
                $ex = $ex['custom']['date'] ?? '';
                if ( is_array( $ex ) ) $ex = $ex['date'] ?? '';
                if ( '' === (string) $ex ) continue;
            }
            $d = CCREC_Rule::sanitize_date( substr( (string) $ex, 0, 10 ) );
            if ( ! $d ) return $fail( __( 'Skips a date that is unreadable — set this one by hand.', 'comms-church-recurring-events' ) );
            $skip[] = $d;
        }
        $skip = array_values( array_unique( $skip ) );

        $rule = new CCREC_Rule( array(
            'freq'         => $freq,
            'interval'     => $interval,
            'weekdays'     => $weekdays,
            'monthly_mode' => $monthly_mode,
            'ends'         => $ends,
            'until'        => $until,
            'count'        => $count,
            'skip'         => $skip,
        ) );

        $note = $skip ? sprintf(
            _n( '%d excluded date carried over.', '%d excluded dates carried over.', count( $skip ), 'comms-church-recurring-events' ),
            count( $skip )
        ) : '';

        return array( 'ok' => true, 'rule' => $rule, 'note' => $note );
    }

    /**
     * Pro lets a rule run at its own time ("the 11am on Christmas week"). Ours can't: every
     * date copies the event. Pro also marks rules "not the same time" when the time given is
     * identical, so compare the times instead of trusting the flag.
     */
    private static function keeps_event_time( array $r, array $custom, $post_id ) {
        $key  = array( 'Daily' => 'day', 'Weekly' => 'week', 'Monthly' => 'month', 'Yearly' => 'year' )[ $custom['type'] ?? '' ] ?? '';
        $same = $custom['same-time'] ?? ( $custom[ $key ]['same-time'] ?? ( $r['same-time'] ?? 'yes' ) );
        $time = $custom['start-time'] ?? null;
        if ( 'no' !== $same || ! $time ) return true;

        if ( is_array( $time ) ) {
            $time = sprintf( '%d:%02d %s', $time['hour'] ?? 0, $time['minute'] ?? 0, $time['meridian'] ?? '' );
        }
        $begin = strtotime( '2000-01-01 ' . trim( $time ) . ' UTC' );
        $start = strtotime( get_post_meta( $post_id, '_EventStartDate', true ) . ' UTC' );
        $end   = strtotime( get_post_meta( $post_id, '_EventEndDate', true ) . ' UTC' );
        if ( false === $begin || ! $start || ! $end || gmdate( 'H:i', $begin ) !== gmdate( 'H:i', $start ) ) return false;

        if ( is_array( $custom['duration'] ?? null ) ) {
            $d      = $custom['duration'];
            $length = (int) ( $d['days'] ?? 0 ) * DAY_IN_SECONDS + (int) ( $d['hours'] ?? 0 ) * HOUR_IN_SECONDS + (int) ( $d['minutes'] ?? 0 ) * MINUTE_IN_SECONDS;
        } elseif ( ! empty( $custom['end-time'] ) && is_string( $custom['end-time'] ) ) {
            $finish = strtotime( '2000-01-01 ' . $custom['end-time'] . ' UTC' );
            if ( false === $finish ) return false;
            $length = $finish - $begin + ( is_numeric( $custom['end-day'] ?? '' ) ? (int) $custom['end-day'] * DAY_IN_SECONDS : 0 );
        } else {
            return true;
        }
        return abs( $length - ( $end - $start ) ) < MINUTE_IN_SECONDS;
    }

    /** Is Events Calendar Pro running? Without it, a restored Pro rule does nothing. */
    public static function pro_active() {
        return class_exists( 'Tribe__Events__Pro__Main' ) || defined( 'EVENTS_CALENDAR_PRO_FILE' );
    }

    // ---- execution ----------------------------------------------------------

    /**
     * Migrate one event.
     *
     * @param bool $detach Remove ECP's rule afterwards so Pro stops managing the event.
     * @return array{ok:bool,created:int,note:string}
     */
    public static function migrate( $post_id, $detach = true ) {
        if ( get_post_meta( $post_id, self::BACKUP_META, true ) ) {
            return array( 'ok' => false, 'created' => 0, 'note' => __( 'Already migrated.', 'comms-church-recurring-events' ) );
        }
        $raw  = get_post_meta( $post_id, self::ECP_META, true );
        $conv = self::plan( $post_id, $raw );

        if ( ! $conv['ok'] ) {
            return array( 'ok' => false, 'created' => 0, 'note' => $conv['note'] );
        }

        /* Keep the original rule. If a church later decides the migration was wrong,
           the ECP definition is still on the post rather than gone. */
        update_post_meta( $post_id, self::BACKUP_META, wp_slash( $raw ) );

        $conv['rule']->save_to( $post_id );
        $result = CCREC_Generator::sync( $post_id, $conv['rule'] );

        /* All or nothing: the Pro rule goes only once every promised date is on the calendar. */
        if ( $result['created'] + $result['kept'] < count( $conv['dates'] ) ) {
            delete_post_meta( $post_id, CCREC_Rule::META_KEY );
            delete_post_meta( $post_id, self::BACKUP_META );
            foreach ( $result['ids'] as $id ) {
                wp_delete_post( $id, true );   // made a moment ago, so nothing of anyone's is lost
            }
            return array( 'ok' => false, 'created' => 0, 'note' => sprintf(
                /* translators: 1: dates created, 2: dates expected */
                __( 'Only %1$d of %2$d dates could be created, so nothing was changed.', 'comms-church-recurring-events' ),
                $result['created'], count( $conv['dates'] )
            ) );
        }

        if ( $detach ) {
            delete_post_meta( $post_id, self::ECP_META );
            self::rebuild_occurrences( $post_id );
        }

        return array( 'ok' => true, 'created' => $result['created'], 'note' => $conv['note'] );
    }

    /**
     * Put the ECP rule back and move the upcoming dates we generated to the Trash. Past
     * dates stay: they are the church's record, and may hold edits.
     *
     * Only with Pro running. Without it the restored rule would do nothing, and the church
     * would lose the whole series.
     */
    public static function rollback( $post_id ) {
        $backup = get_post_meta( $post_id, self::BACKUP_META, true );
        if ( ! $backup || ! self::pro_active() ) return false;

        CCREC_Generator::trash_upcoming( $post_id );
        delete_post_meta( $post_id, CCREC_Rule::META_KEY );
        update_post_meta( $post_id, self::ECP_META, wp_slash( $backup ) );
        delete_post_meta( $post_id, self::BACKUP_META );
        self::rebuild_occurrences( $post_id );
        return true;
    }

    /**
     * Have The Events Calendar work out this event's dates again. It keeps them in its own
     * table and refreshes that only when the event is saved, so without this Pro's old dates
     * would stay on the calendar beside ours, and every date would show twice.
     */
    private static function rebuild_occurrences( $post_id ) {
        $model = '\\TEC\\Events\\Custom_Tables\\V1\\Models\\Event';
        if ( ! class_exists( $model ) ) return;
        try {
            $model::upsert( array( 'post_id' ), $model::data_from_post( $post_id ) );
            $event = $model::find( $post_id, 'post_id' );
            if ( $event ) $event->occurrences()->save_occurrences();
        } catch ( Throwable $e ) {
            // The dates themselves are right. Saving the event refreshes the table.
            do_action( 'tribe_log', 'error', 'Comms.Church Recurring Events', array( 'post' => $post_id, 'error' => $e->getMessage() ) );
        }
    }

    // ---- helpers ------------------------------------------------------------

    /** Human-readable summary of what ECP had, for the preview table. */
    public static function describe_ecp( $ecp ) {
        if ( ! is_array( $ecp ) || empty( $ecp['rules'][0] ) ) return '—';

        $r    = $ecp['rules'][0];
        $type = $r['type'] ?? '?';
        $out  = $type;

        if ( 'Custom' === $type && ! empty( $r['custom']['type'] ) ) {
            $out = $r['custom']['type'];
            $iv  = (int) ( $r['custom']['interval'] ?? 1 );
            if ( $iv > 1 ) $out .= ' ×' . $iv;

            if ( ! empty( $r['custom']['week']['day'] ) ) {
                $names = array( 1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun' );
                $days  = array();
                foreach ( (array) $r['custom']['week']['day'] as $d ) {
                    if ( isset( $names[ (int) $d ] ) ) $days[] = $names[ (int) $d ];
                }
                if ( $days ) $out .= ' (' . implode( ', ', $days ) . ')';
            }
        }

        $end = $r['end-type'] ?? 'Never';
        if ( 'After' === $end )   $out .= ', ' . (int) ( $r['end-count'] ?? 0 ) . '×';
        elseif ( 'On' === $end )  $out .= ', until ' . substr( (string) ( $r['end'] ?? '' ), 0, 10 );
        else                      $out .= ', no end';

        return $out;
    }
}
