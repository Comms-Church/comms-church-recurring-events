<?php
/**
 * CCREC_Expander — turns a rule + a seed date into a concrete list of dates.
 *
 * Pure date math, no WordPress and no side effects, so it can be reasoned about and
 * tested on its own. Everything downstream (creating posts, updating, cleaning up)
 * consumes the list this produces.
 *
 * Two decisions worth knowing:
 *
 * 1. All arithmetic happens in the event's own timezone using DateTimeImmutable, then
 *    formats to a wall-clock string. A weekly 7pm service stays at 7pm across a DST
 *    boundary — which is what a church means by "every Tuesday at 7" — rather than
 *    drifting to 6pm or 8pm as naive UTC-second addition would.
 *
 * 2. Monthly "same date" skips months that lack the date instead of rolling forward.
 *    A rule seeded on the 31st produces Jan 31, Mar 31, May 31 — never Mar 3rd, which
 *    is what PHP's "+1 month" does to February and is never what anyone meant.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class CCREC_Expander {

    /**
     * An event's timezone as an object.
     *
     * TEC stores a site set to a manual offset as "UTC+0", "UTC-5" or "UTC+5.5" — and
     * "UTC+0" is WordPress's own default — but DateTimeZone rejects that spelling. Left
     * alone, every event on such a site silently expanded to no dates at all. Rewrite
     * it as the "+05:30" form PHP does accept; real zone names pass straight through.
     *
     * @throws Exception for a name that is neither a zone nor an offset
     */
    public static function timezone( $name ) {
        $name = trim( (string) $name );
        if ( preg_match( '/^UTC([+-])(\d{1,2})(?:\.(\d+))?$/i', $name, $m ) ) {
            $minutes = isset( $m[3] ) ? (int) round( (float) ( '0.' . $m[3] ) * 60 ) : 0;
            $name    = sprintf( '%s%02d:%02d', $m[1], (int) $m[2], $minutes );
        }
        return new DateTimeZone( '' === $name ? 'UTC' : $name );
    }

    /**
     * @param CCREC_Rule $rule
     * @param string     $seed_start 'Y-m-d H:i:s' — the first occurrence (the event itself)
     * @param string     $timezone   e.g. 'America/New_York'
     * @param string     $from       'Y-m-d H:i:s' in that timezone, usually now. Earlier dates are
     *                               left out, and don't use up the limits on how much we generate.
     * @return string[]  'Y-m-d H:i:s' start datetimes, EXCLUDING the seed, in order
     */
    public static function expand( CCREC_Rule $rule, $seed_start, $timezone = null, $from = null ) {
        if ( ! $rule->is_active() ) return array();

        $until = null;
        try {
            $tz    = self::timezone( $timezone );
            $seed  = new DateTimeImmutable( $seed_start, $tz );
            $start = $from ? max( $seed, new DateTimeImmutable( $from, $tz ) ) : $seed;
            if ( 'until' === $rule->ends && $rule->until ) {
                $until = new DateTimeImmutable( $rule->until . ' 23:59:59', $tz );   // the whole end day
            }
        } catch ( Exception $e ) {
            return array();
        }

        /* Measured from today, not from the seed: a service that has met weekly for four
           years still has next Sunday ahead of it. */
        $horizon = $start->modify( '+' . CCREC_Rule::MAX_YEARS_AHEAD . ' years' );
        $out     = array();
        $nth     = 0;

        foreach ( self::candidates( $rule, $seed ) as $d ) {
            if ( $d > $horizon || ( $until && $d > $until ) ) break;
            if ( $d <= $seed ) continue;

            // "N times" counts from the event itself, so past and skipped dates use up their
            // turn: cancelling one date must not add another at the end.
            if ( 'count' === $rule->ends && ++$nth > $rule->count ) break;
            if ( $d < $start || in_array( $d->format( 'Y-m-d' ), $rule->skip, true ) ) continue;

            $out[] = $d->format( 'Y-m-d H:i:s' );
            if ( count( $out ) >= CCREC_Rule::MAX_OCCURRENCES ) break;
        }

        return $out;
    }

    /**
     * Every date of the pattern in order, without end: the caller decides where to stop.
     * May include dates at or before the seed.
     *
     * @return iterable<DateTimeImmutable>
     */
    private static function candidates( CCREC_Rule $rule, DateTimeImmutable $seed ) {
        switch ( $rule->freq ) {
            case 'daily':   return self::daily( $rule, $seed );
            case 'weekly':  return self::weekly( $rule, $seed );
            case 'monthly': return self::monthly( $rule, $seed );
        }
        return array();
    }

    private static function at_seed_time( DateTimeImmutable $day, DateTimeImmutable $seed ) {
        return $day->setTime( (int) $seed->format( 'H' ), (int) $seed->format( 'i' ), (int) $seed->format( 's' ) );
    }

    private static function daily( $rule, $seed ) {
        for ( $i = 0; ; $i += $rule->interval ) {
            yield $seed->modify( '+' . $i . ' days' );
        }
    }

    private static function weekly( $rule, $seed ) {
        // No weekday chosen means "the day the event is already on".
        $days = $rule->weekdays ?: array( (int) $seed->format( 'w' ) );

        // Walk week by week from the start of the seed's week, emitting each chosen
        // weekday at the seed's time-of-day.
        $week_start = $seed->modify( '-' . (int) $seed->format( 'w' ) . ' days' );
        while ( true ) {
            foreach ( $days as $d ) {
                yield self::at_seed_time( $week_start->modify( '+' . (int) $d . ' days' ), $seed );
            }
            $week_start = $week_start->modify( '+' . $rule->interval . ' weeks' );
        }
    }

    private static function monthly( $rule, $seed ) {
        $day     = (int) $seed->format( 'j' );   // date mode: 1-31
        $weekday = (int) $seed->format( 'w' );   // weekday mode: 0-6
        $nth     = (int) ceil( $day / 7 );       // weekday mode: 1st..5th of the month
        $is_last = $day + 7 > (int) $seed->format( 't' ); // seeded on the last such weekday
        $cursor  = $seed->modify( 'first day of this month' );

        /* Some patterns never come round again (the 30th, every 12 months from February),
           so the caller's stopping date may never arrive. Eight barren years is enough. */
        for ( $empty = 0; $empty < 96; $empty++ ) {
            if ( 'date' !== $rule->monthly_mode ) {
                $candidate = self::nth_weekday_of_month( $cursor, $weekday, $nth, $is_last, $seed );
            } else {
                // Skip months without this date rather than rolling into the next one.
                $candidate = $day <= (int) $cursor->format( 't' )
                    ? self::at_seed_time( $cursor->setDate( (int) $cursor->format( 'Y' ), (int) $cursor->format( 'n' ), $day ), $seed )
                    : null;
            }
            if ( $candidate ) {
                $empty = -1;
                yield $candidate;
            }
            $cursor = $cursor->modify( '+' . $rule->interval . ' months' );
        }
    }

    /**
     * The nth occurrence of $weekday in $cursor's month, at the seed's time.
     * When the seed was the last such weekday, track "last" rather than a fixed nth —
     * a "last Sunday" rule shouldn't skip months that only have four.
     */
    private static function nth_weekday_of_month( DateTimeImmutable $cursor, $weekday, $nth, $is_last, DateTimeImmutable $seed ) {
        $first     = $cursor->modify( 'first day of this month' );
        $offset    = ( $weekday - (int) $first->format( 'w' ) + 7 ) % 7;
        $first_hit = $first->modify( '+' . $offset . ' days' );

        $total_hits = 0;
        $probe      = $first_hit;
        $month      = $probe->format( 'n' );
        while ( $probe->format( 'n' ) === $month ) {
            $total_hits++;
            $probe = $probe->modify( '+7 days' );
        }

        $index = $is_last ? $total_hits : $nth;
        if ( $index > $total_hits ) return null; // e.g. no 5th Tuesday this month

        return $first_hit->modify( '+' . ( ( $index - 1 ) * 7 ) . ' days' )
                         ->setTime( (int) $seed->format( 'H' ), (int) $seed->format( 'i' ), (int) $seed->format( 's' ) );
    }
}
