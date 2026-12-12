<?php

use Give\Donations\Models\Donation;
use Give\Donations\Models\DonationNote;
use Give\Donations\ValueObjects\DonationStatus;

defined('ABSPATH') || exit;

/**
 * An Orboni checkout session, read back, onto its GiveWP donation. The one
 * place a donation changes for a payment: the webhook, the donor's return
 * and the scheduled check all come here with the session as Orboni shows it
 * now, so the donation follows the payment whatever arrives first, twice or
 * out of order.
 *
 * - complete + paid → Complete (GiveWP sends its receipt);
 * - on its way (processing), short of the amount (partially_paid) or held
 *   for the charity's review (held) → Processing, with a note saying what
 *   happened and what to do; a cancelled donation stays Cancelled, with the
 *   note;
 * - that money then gone, as Orboni shows the page unpaid again → let go as
 *   a page that runs out unpaid is: Pending while the page is open,
 *   Abandoned once it has run out; a note and one email to the site's admin;
 * - expired with nothing paid → Abandoned, while the donation still waits;
 * - the donor's "Cancel and go back" with nothing paid and no coin chosen
 *   → Cancelled;
 * - cancelled otherwise, in the trash or deleted → its page, while it can
 *   still be paid with no money on its way, is closed at Orboni ({@see
 *   close_page()}); one with a coin chosen on it, when the charity did not
 *   cancel it, an hour after its end ({@see close_spared()});
 * - money on the page of a donation that no longer waits for it → a note,
 *   and one email when something is to be done ({@see not_waiting()});
 * - a paid donation set back by a stale donation screen or another change
 *   → a note and one email ({@see set_back()}); GiveWP's weekly clean-up
 *   never abandons it ({@see keep_paid()});
 * - a completed donation is taken back only when Orboni says money that paid
 *   it left the chain: the webhook says it (`payment_reversed`), and so does
 *   the session (`review_reason`), in case that was lost. Revoked, until the
 *   session is paid in full again.
 *
 * GiveWP saves a donation's status, and then runs what follows from it:
 * its totals, the receipt, other plugins. Any of them can stop there, and
 * GiveWP does not say when the transaction's id was not saved.
 * {@see META_STEP} keeps how far the donation got, so a later call does what
 * is left and reads it back from the database, and a donation that got
 * there is left to the charity.
 */
class Orboni_GiveWP_Sync
{
    /** What was last applied, "id:status:payment_status": the same state twice adds no second note. */
    public const META_STATE = '_orboni_state';

    public const META_EXPIRES = '_orboni_expires_at';

    /** How far its payment got: PAYING or PAYING_AGAIN, PAID, REVERSING or REVERSED_STEP. */
    public const META_STEP = '_orboni_step';

    /** GiveWP's actions for a completed donation, which run once, ever: BEGUN, RECEIPT, then DONE. */
    public const META_ACTIONS = '_orboni_actions';

    /** NOT_COUNTED while the donation is off GiveWP's totals, COUNTED once it is back on them. */
    public const META_COUNTED = '_orboni_counted';

    /** The webhook events already taken, so a retry or a replay adds nothing twice. */
    public const META_EVENTS = '_orboni_events';

    /** What the site's admin was emailed about, by reason: each reason once. */
    public const META_ALERTED = '_orboni_alerted';

    /** The page the donor's Cancel left as it was for the coin chosen on it, said once. */
    public const META_SPARED = '_orboni_spared';

    /** Seconds after its end that a page with a coin chosen is spared from a cancel that is not the charity's own: a transfer sent from an exchange may take that long to be seen. */
    private const COIN_SECONDS = 3600;

    /** The page a cancel that was not the charity's own left open for the coin chosen on it, with its end: a read-back closes it an hour after it ({@see close_spared()}). */
    public const META_CANCEL_SPARED = '_orboni_cancel_spared';

    /**
     * The donation's page, run out unpaid while the coin chosen on it may
     * still bring the payment ({@see coin_holds()}): judged again at its next
     * read, with its end as last known: ["page" => id, "ends" => time].
     */
    public const META_HELD = '_orboni_held';

    /** What the donation's screen posts as the status it was opened with: GiveWP's own form posts only the status chosen ({@see shown_status_field()}). */
    public const SHOWN_STATUS = 'orboni_shown_status';

    public const EVENTS_KEPT = 30;

    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    private const PAYING = 'paying';

    /** After its money had left: GiveWP's actions for it have run. */
    private const PAYING_AGAIN = 'paying_again';

    private const PAID = 'paid';

    private const REVERSING = 'reversing';

    private const REVERSED_STEP = 'reversed';

    private const BEGUN = 'begun';

    private const RECEIPT = 'receipt';

    private const DONE = 'done';

    private const COUNTED = 'yes';

    private const NOT_COUNTED = 'no';

    /** Statuses no payment changes by itself. GiveWP has had a constant for the trash only since 4.6. */
    private const CLOSED = [DonationStatus::COMPLETE, DonationStatus::REFUNDED, DonationStatus::REVOKED, 'trash'];

    /** When GiveWP completed the donation: it runs its actions while this is empty. */
    private const COMPLETED = '_give_completed_date';

    /** The scheduled read-back: Action Scheduler, which GiveWP ships, or WP-Cron. */
    public const CHECK_HOOK = 'orboni_givewp_check_donation';

    private const CHECK_GROUP = 'orboni';

    /**
     * Minutes after the session is made, then after it expires, that it is
     * read back. Orboni completes a payment that arrives up to a day after
     * its page expired (`late_watch_hours`, 24).
     */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65, 180, 480, 1440, 1500];

    /** Hours after a page expired that Orboni may still take a payment on it. */
    private const LATE_HOURS = 25;

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

    /**
     * A payment on its way or held for review is read back, further apart
     * the longer ago its page ended (at most this many minutes), for as long
     * as Orboni watches a transfer on its way (`pending_watch_days`).
     */
    private const WATCH_LONGEST = 720;

    private const WATCH_DAYS = 14;

    /**
     * The page this request closed for its donation, by the donor's back
     * link: the cancel that follows has nothing more to close.
     *
     * @var array<int, string>
     */
    private static $closed = [];

    /** @var bool a save of GiveWP 4.x's donation screen, through its REST route */
    private static $screen_save = false;

    /** @var bool whether an action of Action Scheduler's is running in this request ({@see by_store()}) */
    private static $in_queue = false;

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    private const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        // However it is cancelled: by an admin, the donor's back link, another plugin.
        add_action('give_update_payment_status', [self::class, 'cancelled'], 10, 2);
        // A paid donation set back, as a donation screen opened before the payment and saved after it does.
        add_action('give_update_payment_status', [self::class, 'set_back'], 10, 3);
        add_filter('rest_request_before_callbacks', [self::class, 'screen_save'], 10, 3);
        // The older donation screen: the status it was opened with, which GiveWP's own form does not post.
        add_action('give_view_donation_details_form_top', [self::class, 'shown_status_field']);
        // Out of Cancelled: the page kept open for its coin is no longer its to close.
        add_action('give_update_payment_status', [self::class, 'taken_up'], 10, 3);
        // GiveWP's weekly clean-up of week-old pending donations (3.0 and 4.x alike).
        add_filter('give_should_update_payment_status', [self::class, 'keep_paid'], 10, 3);
        // An action of Action Scheduler's running (its runner may carry an admin's cookies): {@see by_store()}.
        add_action('action_scheduler_begin_execute', [self::class, 'in_queue']);
        add_action('action_scheduler_after_execute', [self::class, 'out_of_queue']);
        add_action('action_scheduler_failed_execution', [self::class, 'out_of_queue']);
        // GiveWP 4.6's own trash (the donations list, its REST API) saves no status through the model.
        add_action('givewp_donation_trashed', [self::class, 'trashed']);
        // Deleted for good, while its meta is still there: the model's way, then GiveWP's older one.
        add_action('givewp_donation_deleting', [self::class, 'deleting']);
        add_action('give_payment_delete', [self::class, 'deleting']);
        add_action('give_pre_complete_donation', [self::class, 'actions_begin'], PHP_INT_MIN);
        // GiveWP sends the receipt at 999.
        add_action('give_complete_donation', [self::class, 'actions_past_receipt'], 1000);
        add_action('give_complete_donation', [self::class, 'actions_end'], PHP_INT_MAX);
    }

    /** GiveWP's actions begin, for a donation this class is completing and GiveWP never has. */
    public static function actions_begin($donation_id)
    {
        if (in_array(self::meta($donation_id, self::META_STEP), [self::PAYING, self::PAYING_AGAIN], true)
            && self::meta($donation_id, self::META_ACTIONS) === '' && (string) self::meta($donation_id, self::COMPLETED) === '') {
            self::set_meta($donation_id, self::META_ACTIONS, self::BEGUN);
        }
    }

    public static function actions_past_receipt($donation_id)
    {
        if (self::meta($donation_id, self::META_ACTIONS) === self::BEGUN) {
            self::set_meta($donation_id, self::META_ACTIONS, self::RECEIPT);
        }
    }

    public static function actions_end($donation_id)
    {
        if (self::meta($donation_id, self::META_ACTIONS) === self::RECEIPT) {
            self::set_meta($donation_id, self::META_ACTIONS, self::DONE);
        }
    }

    /** @return mixed */
    private static function meta($donation_id, $key)
    {
        return give_get_meta((int) $donation_id, $key, true);
    }

    private static function set_meta($donation_id, $key, $value)
    {
        give_update_meta((int) $donation_id, $key, $value);
    }

    /** @throws RuntimeException when it was not saved */
    private static function keep($donation_id, $key, $value)
    {
        self::set_meta($donation_id, $key, $value);
        self::forget($donation_id);
        if ((string) self::meta($donation_id, $key) !== (string) $value) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only written to the log.
            throw new RuntimeException('The donation\'s '.$key.' was not saved.');
        }
    }

    /** What this request has read of the donation before: another may have changed it since. */
    private static function forget($donation_id)
    {
        wp_cache_delete((int) $donation_id, 'donation_meta');
        Give_Cache::delete_group((int) $donation_id, 'give-donations');
        clean_post_cache((int) $donation_id);
    }

    /**
     * The donation as the database has it.
     *
     * @return Donation|null
     *
     * @throws Exception when it could not be read
     */
    private static function fresh($donation_id)
    {
        global $wpdb;

        self::forget($donation_id);
        $donation = Donation::find((int) $donation_id);
        if ($donation) {
            self::meta($donation_id, self::META_STEP);
        }
        if ((string) $wpdb->last_error !== '') {
            throw new RuntimeException('The donation could not be read.');
        }

        return $donation ?: null;
    }

    /**
     * Whether the session is saved with the donation, read from the database.
     *
     * @throws RuntimeException when that could not be read
     */
    public static function knows($donation_id, $session_id)
    {
        global $wpdb;

        self::forget($donation_id);
        $known = (string) self::meta($donation_id, Orboni_GiveWP_Gateway::META_SESSION) === (string) $session_id;
        if (! $known && (string) $wpdb->last_error !== '') {
            throw new RuntimeException('The donation could not be read.');
        }

        return $known;
    }

    /**
     * A new session, saved with its donation before the donor is sent to it.
     *
     * @throws RuntimeException when it was not saved
     */
    public static function start($donation_id, $session_id, $amount, $expires_at)
    {
        self::keep($donation_id, Orboni_GiveWP_Gateway::META_SESSION, $session_id);
        self::set_meta($donation_id, Orboni_GiveWP_Gateway::META_AMOUNT, $amount);
        self::set_meta($donation_id, self::META_EXPIRES, (int) $expires_at);
        self::note($donation_id, sprintf(
            /* translators: %s: Orboni checkout session id */
            __('Donor sent to the Orboni payment page (session %s).', 'orboni-for-givewp'),
            $session_id
        ));

        $times = [];
        foreach (self::CHECK_AFTER_CREATED as $minutes) {
            $times[] = time() + $minutes * MINUTE_IN_SECONDS;
        }
        foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
            $times[] = (int) $expires_at + $minutes * MINUTE_IN_SECONDS;
        }
        // Read back even when no webhook is set up and the donor never comes back.
        self::schedule_at((int) $donation_id, $times);
    }

    /**
     * The donation's session read back and applied.
     *
     * @param  string  $page  the page the donor came back from, as the way back names it
     * @return array{0: string, 1: array<string, mixed>|null} see {@see locked()}
     */
    public static function sync($donation_id, $event = '', $event_id = '', $page = '')
    {
        return self::locked((int) $donation_id, static function (Donation $donation, array $session) use ($event) {
            self::apply($donation, $session, $event);

            return $session;
        }, $event_id, $page);
    }

    /**
     * The donor went back from the payment page. While nobody may be paying
     * that page (this donation's, open, nothing paid, within its time, no
     * coin chosen on it) it is closed on Orboni, and no other, and the
     * donation cancelled if it still waits; so is one whose page ran out
     * with nothing paid and no coin chosen. A page with a coin chosen on it
     * is left as it is, and the donation waits for it, with a note.
     * Otherwise the donation follows the payment.
     *
     * @param  string  $page  the page the donor left, as the way back names it
     * @return array{0: string, 1: array<string, mixed>|null} see {@see locked()}
     */
    public static function give_up($donation_id, $page = '')
    {
        return self::locked((int) $donation_id, static function (Donation $donation, array $session, Orboni_GiveWP_Api $api) {
            $id = (string) ($session['id'] ?? '');
            if (self::picking((int) $donation->id, $session)) {
                // An address was shown: the donor may have sent to it from an exchange. Neither closed nor cancelled; said once.
                if ((string) self::meta($donation->id, self::META_SPARED) !== $id) {
                    self::set_meta($donation->id, self::META_SPARED, $id);
                    if (($session['status'] ?? '') === 'open') {
                        $text = sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('The donor went back from the Orboni payment page %s after choosing a coin on it, so it was left open and the donation still waits for it: they may have sent the payment from an exchange. A payment that arrives on it completes the donation.', 'orboni-for-givewp'),
                            $id
                        );
                    } else {
                        $text = sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('The donor went back from the Orboni payment page %s, which had run out after a coin was chosen on it. It was not closed and the donation was not cancelled: a payment sent from an exchange in time still arrives on it, and completes the donation.', 'orboni-for-givewp'),
                            $id
                        );
                    }
                    self::note($donation->id, $text);
                }
                self::apply($donation, $session);

                return $session;
            }
            if (self::untouched((int) $donation->id, $session)) {
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    throw new RuntimeException('The payment page could not be closed: '.$closed->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only logged.
                }
                $session = $closed;
                self::$closed[(int) $donation->id] = $id;
            }

            $waits = in_array($donation->status->getValue(), [DonationStatus::PENDING, DonationStatus::ABANDONED], true);
            if (self::state($session) === $id.':expired:unpaid' && $waits && self::belongs((int) $donation->id, $session)) {
                self::move($donation, DonationStatus::CANCELLED, __('The donor left the Orboni payment page without paying; it was closed.', 'orboni-for-givewp'));
                self::set_meta($donation->id, self::META_STATE, self::state($session));
            } else {
                self::apply($donation, $session);
            }

            return $session;
        }, '', $page);
    }

    /**
     * The donation and its session, read for `$work` with the donation to
     * itself: the webhook, the donor's return and a check can land in the
     * same second, and a session or a donation read before the lock could be
     * older than what another request has applied. A step that fails is
     * logged, and a later call goes on from it; the event is taken only
     * after them all.
     *
     * The session is the donation's own. GiveWP makes a new donation, and
     * so a new page, for each form sent: the page a way back names is that
     * one, and an address naming another is answered with the donation's
     * own all the same.
     *
     * @param  callable(Donation, array<string, mixed>, Orboni_GiveWP_Api): array<string, mixed>  $work
     * @param  string  $page  the page the donor came back from, when the way back names one
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken), `none` (no such donation, or it
     *                                                        has no session) or `gone` (Orboni has no such session for this key);
     *                                                        or, to be tried again, `busy`, `unavailable` (Orboni did not answer,
     *                                                        or the key is gone) or `failed`. Then the session, when it was read.
     */
    private static function locked($donation_id, callable $work, $event_id = '', $page = '')
    {
        $lock = 'orboni_givewp_lock_'.$donation_id;
        if (! Orboni_GiveWP_Lock::take($lock)) {
            self::check_again($donation_id);

            return ['busy', null];
        }

        $session = null;
        try {
            $donation = self::fresh($donation_id);
            $session_id = $donation ? (string) self::meta($donation_id, Orboni_GiveWP_Gateway::META_SESSION) : '';
            if ($session_id === '') {
                return ['none', null];
            }
            if ($page !== '' && $page !== $session_id) {
                Orboni_GiveWP_Log::info(sprintf('Donation %d: the way back named session %s, which is not its own; its own (%s) is read.', $donation_id, $page, $session_id), ['donation_id' => $donation_id]);
            }

            $taken = self::meta($donation_id, self::META_EVENTS);
            $taken = is_array($taken) ? $taken : [];
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $api = new Orboni_GiveWP_Api(Orboni_GiveWP_Settings::key_for_session($session_id));
            $read = $api->get_session($session_id);
            if (is_wp_error($read) && self::not_found($read)) {
                // Not this key's (test and live switched, a site moved): asking again finds no more.
                Orboni_GiveWP_Log::error(sprintf('Donation %d: Orboni has no session %s for this key.', $donation_id, $session_id), ['donation_id' => $donation_id]);

                return ['gone', null];
            }
            if (is_wp_error($read)) {
                Orboni_GiveWP_Log::error(sprintf('Donation %d: could not read session %s: %s', $donation_id, $session_id, $read->get_error_message()), ['donation_id' => $donation_id]);
                self::check_again($donation_id);

                return ['unavailable', null];
            }
            $session = $read;
            $session = $work($donation, $session, $api);
            self::keep_watching($donation_id, $session);

            if ($event_id !== '') {
                $taken[] = $event_id;
                self::set_meta($donation_id, self::META_EVENTS, array_slice($taken, -self::EVENTS_KEPT));
            }

            return ['applied', $session];
        } catch (Throwable $e) {
            Orboni_GiveWP_Log::error(sprintf('Donation %d: %s Tried again later.', $donation_id, $e->getMessage()), ['donation_id' => $donation_id]);
            self::check_again($donation_id);

            return ['failed', $session];
        } finally {
            Orboni_GiveWP_Lock::release($lock);
        }
    }

    /**
     * Money arrived, or is on its way, on this session.
     *
     * @param  array<string, mixed>  $session
     */
    public static function has_money(array $session)
    {
        return in_array((string) ($session['payment_status'] ?? ''), ['processing', 'partially_paid', 'held', 'paid'], true);
    }

    /** @param  list<int>  $times */
    private static function schedule_at($donation_id, array $times)
    {
        try {
            if (function_exists('as_schedule_single_action')) {
                $args = ['donation_id' => $donation_id];
                as_unschedule_all_actions(self::CHECK_HOOK, $args, self::CHECK_GROUP);
                foreach (array_unique($times) as $time) {
                    as_schedule_single_action($time, self::CHECK_HOOK, $args, self::CHECK_GROUP);
                }

                return;
            }

            wp_clear_scheduled_hook(self::CHECK_HOOK, [$donation_id]);
            foreach (array_unique($times) as $time) {
                wp_schedule_single_event($time, self::CHECK_HOOK, [$donation_id]);
            }
        } catch (Throwable $e) {
            // Action Scheduler throws when it cannot save one.
            Orboni_GiveWP_Log::error(sprintf('Donation %d: its checks could not be scheduled: %s', $donation_id, $e->getMessage()), ['donation_id' => $donation_id]);
        }
    }

    /** Seconds to the next read-back: a quarter of the time since the page ended, from 15 minutes to `$longest`. */
    private static function back_off($since, $longest)
    {
        return (int) min(max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $since / 4), $longest);
    }

    /**
     * Another read-back soon, after one that could not be done; further
     * apart the longer ago the page ended. For three days after it, or, for
     * a payment watched ({@see on_watch()}), for as long as it is watched: a
     * read that fails then is the only one left.
     */
    private static function check_again($donation_id)
    {
        // Not kept before 1.0.2: a page is open for an hour.
        $ends = (int) self::meta($donation_id, self::META_EXPIRES) ?: (int) get_post_time('U', true, $donation_id) + HOUR_IN_SECONDS;
        $past = time() - $ends;
        if (self::on_watch($donation_id)) {
            self::watch($donation_id, $past);
        } elseif ($past < self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
            self::add_check($donation_id, time() + self::back_off($past, DAY_IN_SECONDS));
        }
    }

    /**
     * A payment on its way, held for the charity's review, or part paid on a
     * page still open, for a donation that still waits for it: read back
     * again, further apart the longer ago its page ended, for 14 days, so it
     * is completed once final even when no webhook comes. Orboni watches a
     * transfer on its way that long, and held money completes only once the
     * charity accepts it.
     *
     * @param  array<string, mixed>  $session  as just applied
     */
    private static function keep_watching($donation_id, array $session)
    {
        if (! self::watched((string) ($session['status'] ?? ''), (string) ($session['payment_status'] ?? ''))) {
            return;
        }

        try {
            $donation = self::fresh($donation_id);
            if (! $donation || ! self::belongs((int) $donation->id, $session) || ! self::waits($donation)) {
                return;
            }
        } catch (Throwable $e) {
            // Not read now: watched as it was, or no check would come once the fixed ones are over.
        }
        self::watch($donation_id, time() - (int) ($session['expires_at'] ?? 0));
    }

    /** A page in that state is watched: money on its way, held, or part paid while it is open. */
    private static function watched($status, $payment)
    {
        return in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && $status === 'open');
    }

    /** The donation's page, as last applied, is watched, and the donation still waits for it. */
    private static function on_watch($donation_id)
    {
        $state = explode(':', (string) self::meta($donation_id, self::META_STATE));
        if (count($state) !== 3 || $state[0] !== (string) self::meta($donation_id, Orboni_GiveWP_Gateway::META_SESSION) || ! self::watched($state[1], $state[2])) {
            return false;
        }

        try {
            $donation = self::fresh($donation_id);
        } catch (Throwable $e) {
            // Not read now: as it was last seen.
            return true;
        }

        return $donation !== null && self::waits($donation);
    }

    /** The next read-back of a watched payment, `$since` seconds after its page ended: until WATCH_DAYS after it. */
    private static function watch($donation_id, $since)
    {
        if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
            self::add_check($donation_id, time() + self::back_off($since, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        }
    }

    /**
     * Still waiting for its payment: not completed, refunded or in the
     * trash, and not revoked, unless its payment was taken back here.
     */
    private static function waits(Donation $donation)
    {
        $status = $donation->status->getValue();
        if ($status === DonationStatus::REVOKED) {
            return in_array((string) self::meta($donation->id, self::META_STEP), [self::REVERSING, self::REVERSED_STEP], true);
        }

        return ! in_array($status, self::CLOSED, true);
    }

    /** A read-back at `$at`, unless one comes sooner. */
    private static function add_check($donation_id, $at)
    {
        try {
            if (function_exists('as_schedule_single_action')) {
                $args = ['donation_id' => $donation_id];
                // Not as_next_scheduled_action(): it answers for the check that is running now.
                $sooner = as_get_scheduled_actions([
                    'hook' => self::CHECK_HOOK, 'args' => $args, 'group' => self::CHECK_GROUP, 'status' => ActionScheduler_Store::STATUS_PENDING,
                    'date' => $at, 'date_compare' => '<=', 'per_page' => 1,
                ], 'ids');
                if (! $sooner) {
                    as_schedule_single_action($at, self::CHECK_HOOK, $args, self::CHECK_GROUP);
                }

                return;
            }

            $next = wp_next_scheduled(self::CHECK_HOOK, [$donation_id]);
            if ($next === false || $next > $at) {
                wp_schedule_single_event($at, self::CHECK_HOOK, [$donation_id]);
            }
        } catch (Throwable $e) {
            Orboni_GiveWP_Log::error(sprintf('Donation %d: another check could not be scheduled: %s', $donation_id, $e->getMessage()), ['donation_id' => $donation_id]);
        }
    }

    /** A scheduled read-back; then the page a cancel left open for its coin. */
    public static function check($donation_id)
    {
        $id = (string) self::meta($donation_id, Orboni_GiveWP_Gateway::META_SESSION);
        if ($id !== '' && Orboni_GiveWP_Settings::key_for_session($id) !== '') {
            self::sync((int) $donation_id);
            self::close_spared((int) $donation_id);
        }
    }

    /**
     * A donation cancelled (by an admin, the donor's back link once the page
     * ran out, another plugin) or put in the trash through its model: its
     * page is closed ({@see close_page()}). A cancel that is not the
     * charity's own ({@see by_store()}: another plugin's scheduled work, a
     * request of someone who may not edit donations) leaves a page with a
     * coin chosen on it open for a while ({@see coin_waits()}); the donor's
     * own Cancel never cancels a donation with such a page ({@see give_up()}).
     *
     * @param  int  $donation_id
     * @param  string  $status  the donation's new status
     */
    public static function cancelled($donation_id, $status)
    {
        if (in_array($status, [DonationStatus::CANCELLED, 'trash'], true)) {
            self::close_page((int) $donation_id, (string) $status, true, $status === 'trash' || self::by_store());
        }
    }

    /**
     * Out of Cancelled (paid on its page, or taken up again by hand): the
     * page a cancel left open for its coin is no longer its to close ({@see
     * close_spared()}).
     *
     * @param  int  $donation_id
     * @param  string  $status  the donation's new status
     * @param  string  $old  the one it had
     */
    public static function taken_up($donation_id, $status, $old)
    {
        if ((string) $old !== DonationStatus::CANCELLED || (string) $status === DonationStatus::CANCELLED) {
            return;
        }
        try {
            self::forget($donation_id);
            if (self::meta($donation_id, self::META_CANCEL_SPARED)) {
                give_delete_meta((int) $donation_id, self::META_CANCEL_SPARED);
            }
        } catch (Throwable $e) {
            // A listener of GiveWP's: the change itself goes on, and close_spared() checks the status again.
            Orboni_GiveWP_Log::error(sprintf('Donation %d: the page its cancel left open could not be let go: %s', (int) $donation_id, $e->getMessage()), ['donation_id' => (int) $donation_id]);
        }
    }

    /**
     * GiveWP's weekly clean-up abandons every pending donation a week old:
     * never one this plugin paid, or is recording or taking back the payment
     * of, which a stale donation screen or a change by hand may have set
     * back to Pending ({@see set_back()} says so): abandoned, it would read
     * as a donation the donor gave up.
     *
     * @param  bool  $change
     * @param  int  $donation_id
     * @param  string  $status  the new status
     * @return bool
     */
    public static function keep_paid($change, $donation_id, $status)
    {
        if (! $change || (string) $status !== DonationStatus::ABANDONED || ! doing_action('give_weekly_scheduled_events')) {
            return $change;
        }
        self::forget($donation_id);
        if (in_array((string) self::meta($donation_id, self::META_STEP), [self::PAYING, self::PAYING_AGAIN, self::PAID, self::REVERSING], true)) {
            Orboni_GiveWP_Log::info(sprintf('Donation %d: paid with crypto, so GiveWP\'s weekly clean-up does not abandon it.', (int) $donation_id), ['donation_id' => (int) $donation_id]);

            return false;
        }

        return $change;
    }

    /**
     * Inside GiveWP's older donation screen, the status it shows as it is
     * drawn: GiveWP's form posts only the status chosen, so its save could
     * not tell a screen opened before a payment from a change made on
     * purpose ({@see set_back()}). Only on a donation with an Orboni page.
     *
     * @param  int  $donation_id
     */
    public static function shown_status_field($donation_id)
    {
        $status = get_post_status((int) $donation_id);
        if (is_string($status) && (string) self::meta($donation_id, Orboni_GiveWP_Gateway::META_SESSION) !== '') {
            echo '<input type="hidden" name="'.esc_attr(self::SHOWN_STATUS).'" value="'.esc_attr($status).'"/>';
        }
    }

    /** The status the donation's screen was opened with, as it posts it ({@see shown_status_field()}); an empty string when it posts none. */
    private static function shown_status()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read inside the donation screen's own save, which checked its nonce first.
        return isset($_POST[self::SHOWN_STATUS]) && is_string($_POST[self::SHOWN_STATUS]) ? sanitize_key(wp_unslash($_POST[self::SHOWN_STATUS])) : '';
    }

    /** An action of Action Scheduler's begins: {@see by_store()}. */
    public static function in_queue()
    {
        self::$in_queue = true;
    }

    /** An action of Action Scheduler's ended, or failed. */
    public static function out_of_queue()
    {
        self::$in_queue = false;
    }

    /**
     * A change the charity made itself: by someone who may edit donations,
     * on a request of their own. Never WP-Cron's or Action Scheduler's work
     * (another plugin's): their runner may carry the cookies of whoever's
     * visit started it, an admin's too.
     */
    private static function by_store()
    {
        return current_user_can('edit_give_payments') && ! wp_doing_cron() && ! self::$in_queue;
    }

    /**
     * A donation its payment completed, moved by someone else to a status
     * that is not paid. GiveWP's older donation screen posts the status it
     * was opened with ({@see shown_status_field()}): one opened before the
     * payment and saved after it sets back the status it showed, and only
     * that save is said to be a stale one, asking to set it back; a save of
     * a screen opened after the payment, one that posts no such status, and
     * GiveWP 4.x's own screen, which posts none, are said to be a change on
     * its screen; any other change (another plugin, an update on purpose) is
     * said to be one. Nothing is changed back: a note says so, and the
     * site's admin gets one email. Not Refunded, Revoked or the trash, which
     * nobody sets by mistake, and not this plugin's own change after money
     * left the chain, made while its step says so.
     *
     * @param  int  $donation_id
     * @param  string  $status  the donation's new status
     * @param  string  $old  the one it had
     */
    public static function set_back($donation_id, $status, $old)
    {
        $donation_id = (int) $donation_id;
        $status = (string) $status;
        if ((string) $old !== DonationStatus::COMPLETE || in_array($status, [DonationStatus::COMPLETE, DonationStatus::REFUNDED, DonationStatus::REVOKED, 'trash'], true)) {
            return;
        }
        try {
            self::forget($donation_id);
            $paid_by = (string) self::meta($donation_id, '_give_payment_transaction_id');
            if ((string) self::meta($donation_id, self::META_STEP) !== self::PAID || $paid_by !== (string) self::meta($donation_id, Orboni_GiveWP_Gateway::META_SESSION)) {
                return;
            }
            // GiveWP's donation screen, saved: the older one (3.x and 4.x) and 4.x's own, through its REST route. The older one
            // posts the status chosen, and the plugin's field the status it was opened with: another than the donation had means
            // it was opened before the payment. 4.x's route posts none of its own.
            $screen = doing_action('give_update_payment_details') || self::$screen_save;
            $shown = doing_action('give_update_payment_details') ? self::shown_status() : '';
            if ($shown !== '' && $shown !== DonationStatus::COMPLETE) {
                $kind = 'set_back';
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the donation's new status, e.g. "Pending", 3: the status its screen showed, e.g. "Pending" */
                    __('This donation was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s by its screen, which was opened while the donation was %3$s, before the payment, and saved after it. If that was not meant, set it back to Completed.', 'orboni-for-givewp'),
                    $paid_by,
                    DonationStatus::labels()[$status] ?? $status,
                    DonationStatus::labels()[$shown] ?? $shown
                );
            } elseif ($screen) {
                $kind = 'set_on_screen';
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the donation's new status, e.g. "Pending" */
                    __('This donation was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s on its screen.', 'orboni-for-givewp'),
                    $paid_by,
                    DonationStatus::labels()[$status] ?? $status
                );
            } else {
                $kind = 'set_elsewhere';
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the donation's new status, e.g. "Pending" */
                    __('This donation was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s by another change than its screen (another plugin, or a change made on purpose). Check that it should not be Completed.', 'orboni-for-givewp'),
                    $paid_by,
                    DonationStatus::labels()[$status] ?? $status
                );
            }
            self::note($donation_id, $text);
            // Each kind its own email: a change on its screen said first never keeps a stale save's from being sent.
            self::alert($donation_id, $kind.':'.$paid_by.':'.$status, $text);
        } catch (Throwable $e) {
            // A listener of GiveWP's: the change itself goes on.
            Orboni_GiveWP_Log::error(sprintf('Donation %d: set to %s after it was paid, but that could not be noted: %s', $donation_id, $status, $e->getMessage()), ['donation_id' => $donation_id]);
        }
    }

    /**
     * A request to GiveWP 4.x's own REST route for one donation that
     * changes it: what its donation screen sends when it is saved.
     *
     * @param  mixed  $response
     * @param  mixed  $handler
     * @param  mixed  $request
     * @return mixed the response, as it is
     */
    public static function screen_save($response, $handler, $request)
    {
        if ($request instanceof WP_REST_Request && in_array($request->get_method(), ['POST', 'PUT', 'PATCH'], true)
            && preg_match('#^/givewp/v3/donations/\d+$#', (string) $request->get_route()) === 1) {
            self::$screen_save = true;
        }

        return $response;
    }

    /**
     * An email to the site's admin address, once a donation and reason:
     * what needs their attention, and the donation's screen.
     *
     * @return bool whether it was sent now
     */
    private static function alert($donation_id, $reason, $text)
    {
        $donation_id = (int) $donation_id;
        self::forget($donation_id);
        $alerted = self::meta($donation_id, self::META_ALERTED);
        $alerted = is_array($alerted) ? array_values(array_filter($alerted, 'is_string')) : [];
        if (in_array($reason, $alerted, true)) {
            return false;
        }
        $alerted[] = $reason;
        self::set_meta($donation_id, self::META_ALERTED, $alerted);

        try {
            $sent = wp_mail((string) get_option('admin_email'), sprintf(
                /* translators: 1: site name, 2: donation number */
                __('[%1$s] A crypto donation needs your attention: donation %2$s', 'orboni-for-givewp'),
                wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
                (string) give_get_payment_number($donation_id)
            ), $text."\n\n".sprintf(
                /* translators: %s: the donation's screen in the admin */
                __('The donation: %s', 'orboni-for-givewp'),
                admin_url('edit.php?post_type=give_forms&page=give-payment-history&view=view-payment-details&id='.$donation_id)
            )."\n");
        } catch (Throwable $e) {
            // Another plugin's mailer: the note says it all the same, and it is not tried again.
            Orboni_GiveWP_Log::error(sprintf('Donation %d: the email to the site\'s admin could not be sent (%s): %s', $donation_id, $reason, $e->getMessage()), ['donation_id' => $donation_id]);

            return false;
        }
        if (! $sent) {
            // The site's mailer refused it: the note says it all the same, and it is not tried again.
            Orboni_GiveWP_Log::error(sprintf('Donation %d: the email to the site\'s admin could not be sent (%s).', $donation_id, $reason), ['donation_id' => $donation_id]);

            return false;
        }
        Orboni_GiveWP_Log::info(sprintf('Donation %d: the site\'s admin was emailed (%s).', $donation_id, $reason), ['donation_id' => $donation_id]);

        return true;
    }

    /**
     * Put in the trash by GiveWP's own action, once it is.
     *
     * @param  Donation  $donation
     */
    public static function trashed($donation)
    {
        if ($donation instanceof Donation) {
            self::close_page((int) $donation->id, 'trash', true);
        }
    }

    /**
     * About to be deleted for good: its page is closed while its meta is
     * still there. Only logged: the donation, and its notes, are going.
     *
     * @param  Donation|int  $donation
     */
    public static function deleting($donation)
    {
        self::close_page((int) ($donation instanceof Donation ? $donation->id : $donation), 'deleted', false);
    }

    /**
     * The page of a donation that no longer waits for it, closed at Orboni
     * while it may still be paid. That is while it is open, and for a day
     * after it expired: Orboni completes a payment that arrives that late,
     * which would complete the donation. Closed, what arrives is held for
     * the charity's review in the Orboni dashboard. Paid meanwhile, it stays
     * paid: the webhook or a check says so on the donation.
     *
     * A payment already on the page is never turned into one held for
     * review: on its way, part paid while the page is open, or paid and not
     * recorded here yet, the page is left as it is, and a note says so.
     * WordPress tells its listeners after the change, so this is all that
     * can be done for it. And a page this site last saw run out or paid,
     * more than LATE_HOURS after its end, is not asked about: a bulk action
     * on old donations sends nothing to Orboni. The page is asked once, with
     * a short wait, inside the request that cancels, trashes or deletes:
     * once Orboni is not reached, no other donation of that request is
     * asked, and each one left unread gets its note (or its log line).
     *
     * A cancel that is not the charity's own ({@see by_store()}) leaves a
     * page with a coin chosen on it open while it is open and for an hour
     * after its end: the donor may have sent the payment from an exchange. A
     * note says so, and a read-back closes it then ({@see close_spared()}).
     *
     * @param  string  $why  the donation's new status, or "deleted"
     * @param  bool  $noted  whether the donation takes a note: not while it is deleted
     * @param  bool  $by_store  whether the charity did it ({@see by_store()}), or it is the trash or a delete
     */
    private static function close_page($donation_id, $why, $noted, $by_store = true)
    {
        $id = (string) self::meta($donation_id, Orboni_GiveWP_Gateway::META_SESSION);
        $secret = $id !== '' ? Orboni_GiveWP_Settings::key_for_session($id) : '';
        if ($secret === '' || (self::$closed[$donation_id] ?? '') === $id || self::ruled_out($donation_id, $id)) {
            return;
        }

        try {
            $api = new Orboni_GiveWP_Api($secret, true);
            $session = $api->get_session($id);
            if (is_wp_error($session)) {
                // Orboni has no such page: nothing can be paid on it. Otherwise it is not closed
                // unread, as it may have money on its way; nothing asks again.
                if (! self::not_found($session)) {
                    Orboni_GiveWP_Log::error(sprintf('Donation %d: %s, but session %s could not be read, so it was not closed: %s', $donation_id, $why, $id, $session->get_error_message()), ['donation_id' => $donation_id]);
                    if ($noted) {
                        self::note($donation_id, sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This donation no longer waits for its payment, but its Orboni payment page %s could not be read, so it was not closed. Check it in the Orboni dashboard, and close it there unless a payment is on its way on it, so that money sent to it later is held for your review.', 'orboni-for-givewp'),
                            $id
                        ));
                    }
                }

                return;
            }
            if (! self::belongs($donation_id, $session)) {
                // Another site's or another donation's, such as a copy of this site's database: never closed from here.
                Orboni_GiveWP_Log::error(sprintf('Donation %d: %s, but session %s is not this donation\'s, so it was not closed.', $donation_id, $why, $id), ['donation_id' => $donation_id]);

                return;
            }
            if (self::moving($donation_id, $session)) {
                $said = sprintf('Donation %d: %s, but money is on its way on session %s; it was not closed.', $donation_id, $why, $id);
                if ($noted) {
                    Orboni_GiveWP_Log::info($said, ['donation_id' => $donation_id]);
                    self::note($donation_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This donation no longer waits for its payment, but money is on its way on its Orboni payment page %s, so the page was not closed. Check the payment in the Orboni dashboard.', 'orboni-for-givewp'),
                        $id
                    ));
                } else {
                    // No note can say it: always in the log.
                    Orboni_GiveWP_Log::error($said, ['donation_id' => $donation_id]);
                }

                return;
            }
            if (! self::payable($session)) {
                return;
            }
            if (! $by_store && self::coin_waits($session)) {
                // Kept with its end: a read-back looks at it when it should have run out, and closes it an hour after.
                $ends = self::spare_end($session);
                self::set_meta($donation_id, self::META_CANCEL_SPARED, [$id => $ends]);
                self::forget($donation_id);
                $kept = self::meta($donation_id, self::META_CANCEL_SPARED);
                if (! is_array($kept) || ! isset($kept[$id])) {
                    Orboni_GiveWP_Log::error(sprintf('Donation %d: %s, but a coin is chosen on session %s, so it was left open; its end could not be kept, so it is not closed an hour after it.', $donation_id, $why, $id), ['donation_id' => $donation_id]);
                    self::note($donation_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This donation was cancelled, but a coin was chosen on its Orboni payment page %s, so the page was left open: the donor may have sent the payment from an exchange, and a payment that arrives on it still completes this donation. It could not be kept to close later: close it in the Orboni dashboard an hour after its end, unless money is on its way on it.', 'orboni-for-givewp'),
                        $id
                    ));

                    return;
                }
                Orboni_GiveWP_Log::info(sprintf('Donation %d: %s, but a coin is chosen on session %s; it is closed an hour after its end.', $donation_id, $why, $id), ['donation_id' => $donation_id]);
                self::note($donation_id, sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('This donation was cancelled, but a coin was chosen on its Orboni payment page %s, so the page was left open for now: the donor may have sent the payment from an exchange, and a payment that arrives on it still completes this donation. An hour after the page\'s end it is closed, unless money is on its way on it.', 'orboni-for-givewp'),
                    $id
                ));
                self::add_check($donation_id, self::spare_look($ends));

                return;
            }

            $session = $api->expire_session($id);
            if (is_wp_error($session)) {
                if (self::not_found($session)) {
                    return;
                }
                Orboni_GiveWP_Log::error(sprintf('Donation %d: %s, but session %s could not be closed: %s', $donation_id, $why, $id, $session->get_error_message()), ['donation_id' => $donation_id]);
                if ($noted) {
                    self::note($donation_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This donation no longer waits for its payment, but its Orboni payment page %s could not be closed. Close it in the Orboni dashboard, so that money sent to it is held for your review.', 'orboni-for-givewp'),
                        $id
                    ));
                }

                return;
            }
            // Orboni answers a page it would not close as it is: only closed_at says it was.
            if (! empty($session['closed_at'])) {
                self::$closed[$donation_id] = $id;
                Orboni_GiveWP_Log::info(sprintf('Donation %d: %s, so session %s was closed.', $donation_id, $why, $id), ['donation_id' => $donation_id]);
                if ($noted) {
                    self::note($donation_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This donation no longer waits for its payment: its Orboni payment page %s is closed, and money sent to it from now on is held for your review in the Orboni dashboard.', 'orboni-for-givewp'),
                        $id
                    ));
                }
            }
        } catch (Throwable $e) {
            // A listener of GiveWP's: the change itself goes on.
            Orboni_GiveWP_Log::error(sprintf('Donation %d: %s, but its page was not closed: %s', $donation_id, $why, $e->getMessage()), ['donation_id' => $donation_id]);
        }
    }

    /**
     * The page a cancel that was not the charity's own left open for the
     * coin chosen on it ({@see close_page()}), with its end. A read-back
     * that finds it past that end reads it, under the donation's lock, while
     * the donation is still Cancelled. Still open, held by Orboni past its
     * time (a network it cannot read), it is looked at again a quarter of an
     * hour later, and its end is kept as that look ({@see spare_end()}):
     * when that look finds it run out, it ran out before then. Run out, it
     * waits until an hour after the later of that end and Orboni's, then it
     * is closed while it is this donation's, nothing is paid or on its way on
     * it, and Orboni could still complete a payment on it ({@see payable()}).
     * Money on it leaves it open, as a cancel does. One Orboni could not be
     * read about, or would not close, is tried again a quarter of an hour
     * later. Past LATE_HOURS after its end it is let go: Orboni completes
     * nothing on it any more.
     */
    private static function close_spared($donation_id)
    {
        $donation_id = (int) $donation_id;
        try {
            $donation = self::fresh($donation_id);
            $spared = $donation ? self::meta($donation_id, self::META_CANCEL_SPARED) : [];
        } catch (Throwable $e) {
            Orboni_GiveWP_Log::error(sprintf('Donation %d: the page left open for its coin could not be read: %s', $donation_id, $e->getMessage()), ['donation_id' => $donation_id]);
            self::check_again($donation_id);

            return;
        }
        if (! is_array($spared) || $spared === []) {
            return;
        }
        $lock = 'orboni_givewp_lock_'.$donation_id;
        if (! Orboni_GiveWP_Lock::take($lock)) {
            self::check_again($donation_id);

            return;
        }
        try {
            $donation = self::fresh($donation_id);
            $spared = $donation ? self::meta($donation_id, self::META_CANCEL_SPARED) : [];
            if (! $donation || ! is_array($spared)) {
                return;
            }
            $left = [];
            $retry = false;
            foreach ($spared as $id => $ends) {
                $id = (string) $id;
                $ends = (int) $ends;
                $secret = Orboni_GiveWP_Settings::key_for_session($id);
                if ($donation->status->getValue() !== DonationStatus::CANCELLED || $ends < time() - self::LATE_HOURS * HOUR_IN_SECONDS || $secret === '') {
                    continue;
                }
                if ($ends > time()) {
                    // Not run out yet, as far as anyone knows: nothing to look at.
                    $left[$id] = $ends;

                    continue;
                }
                $api = new Orboni_GiveWP_Api($secret, true);
                $session = $api->get_session($id);
                if (is_wp_error($session)) {
                    if (! self::not_found($session)) {
                        Orboni_GiveWP_Log::error(sprintf('Donation %d: session %s, left open for its coin, could not be read to close it: %s', $donation_id, $id, $session->get_error_message()), ['donation_id' => $donation_id]);
                        $left[$id] = $ends;
                        $retry = true;
                    }

                    continue;
                }
                if (! self::belongs($donation_id, $session)) {
                    continue;
                }
                if (($session['status'] ?? '') === 'open') {
                    $left[$id] = max($ends, self::spare_end($session));

                    continue;
                }
                // The later of its end as kept (it was seen open until then) and Orboni's.
                $ends = max($ends, (int) ($session['expires_at'] ?? 0));
                if ($ends + self::COIN_SECONDS > time()) {
                    $left[$id] = $ends;

                    continue;
                }
                if ((string) ($session['payment_status'] ?? '') !== 'unpaid' || ! self::payable($session)) {
                    continue;
                }
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    if (! self::not_found($closed)) {
                        Orboni_GiveWP_Log::error(sprintf('Donation %d: session %s, left open for its coin, could not be closed: %s', $donation_id, $id, $closed->get_error_message()), ['donation_id' => $donation_id]);
                        $left[$id] = $ends;
                        $retry = true;
                    }

                    continue;
                }
                // Orboni answers a page it would not close as it is: only closed_at says it was.
                if (! empty($closed['closed_at'])) {
                    Orboni_GiveWP_Log::info(sprintf('Donation %d: session %s, left open for its coin, closed an hour after its end.', $donation_id, $id), ['donation_id' => $donation_id]);
                    self::note($donation_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('Its Orboni payment page %s, left open for the coin chosen on it when this donation was cancelled, is closed now, an hour after its end: money sent to it from now on is held for your review in the Orboni dashboard.', 'orboni-for-givewp'),
                        $id
                    ));
                }
            }
            if ($left !== $spared) {
                if ($left === []) {
                    give_delete_meta($donation_id, self::META_CANCEL_SPARED);
                } else {
                    self::set_meta($donation_id, self::META_CANCEL_SPARED, $left);
                }
            }
            if ($left !== []) {
                $next = min(array_map([self::class, 'spare_look'], $left));
                // Never sooner than CHECK_AGAIN minutes after a read or close that failed, nor in a loop.
                self::add_check($donation_id, max($next, time() + ($retry ? self::CHECK_AGAIN * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS)));
            }
        } catch (Throwable $e) {
            Orboni_GiveWP_Log::error(sprintf('Donation %d: the page left open for its coin was not closed: %s', $donation_id, $e->getMessage()), ['donation_id' => $donation_id]);
            self::check_again($donation_id);
        } finally {
            Orboni_GiveWP_Lock::release($lock);
        }
    }

    /**
     * A page with a coin chosen, left open by a cancel: when it ends, as
     * kept. Orboni's end while it is open before it; one Orboni still shows
     * open past its time (a network it cannot read) is open at least until it
     * is looked at again, CHECK_AGAIN minutes on, so the hour after it counts
     * from no sooner than it ran out.
     *
     * @param  array<string, mixed>  $session
     */
    private static function spare_end(array $session)
    {
        $ends = (int) ($session['expires_at'] ?? 0);

        return ($session['status'] ?? '') === 'open' && $ends <= time() ? time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS : $ends;
    }

    /** When a page a cancel left open is to be looked at: at its end while that is ahead, an hour after it once it is past. */
    private static function spare_look($ends)
    {
        return (int) $ends > time() ? (int) $ends : (int) $ends + self::COIN_SECONDS;
    }

    /**
     * A page with a coin chosen on it, open or ended less than an hour ago
     * (COIN_SECONDS): an address was shown, and a transfer sent from an
     * exchange may not be seen yet.
     *
     * @param  array<string, mixed>  $session
     */
    private static function coin_waits(array $session)
    {
        return ! empty($session['payment'])
            && (($session['status'] ?? '') === 'open' || (int) ($session['expires_at'] ?? 0) > time() - self::COIN_SECONDS);
    }

    /**
     * A page this site last saw paid, or run out more than LATE_HOURS ago:
     * nothing can be closed on it.
     */
    private static function ruled_out($donation_id, $id)
    {
        $state = explode(':', (string) self::meta($donation_id, self::META_STATE));
        if (count($state) !== 3 || $state[0] !== $id) {
            return false;
        }

        return $state[1] === 'complete'
            || ($state[1] !== 'open' && (int) self::meta($donation_id, self::META_EXPIRES) < time() - self::LATE_HOURS * HOUR_IN_SECONDS);
    }

    /**
     * Money on the page that closing it would turn into a payment held for
     * review: on its way, part paid while the page is open, or paid and not
     * recorded on the donation yet.
     *
     * @param  array<string, mixed>  $session
     */
    private static function moving($donation_id, array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');
        $state = self::state($session);

        return $payment === 'processing' || ($payment === 'partially_paid' && $status === 'open')
            || ($state === ($session['id'] ?? '').':complete:paid' && (string) self::meta($donation_id, self::META_STATE) !== $state);
    }

    /**
     * A page Orboni may still complete a payment on: open, or expired less
     * than LATE_HOURS ago, not closed and not held for review (Orboni does
     * not close one held: it answers it unchanged).
     *
     * @param  array<string, mixed>  $session
     */
    private static function payable(array $session)
    {
        $status = (string) ($session['status'] ?? '');

        return $status === 'open' || ($status === 'expired' && empty($session['closed_at']) && empty($session['needs_review'])
            && (int) ($session['expires_at'] ?? 0) > time() - self::LATE_HOURS * HOUR_IN_SECONDS);
    }

    /** Orboni has no such session (another key's mode, a site moved). */
    private static function not_found(WP_Error $error)
    {
        $data = $error->get_error_data();

        return $error->get_error_code() === 'orboni_bad_session_id' || (is_array($data) && (int) ($data['status'] ?? 0) === 404);
    }

    /**
     * This donation's session: made for it by this site. The webhook checks
     * the same before anything is read back, and a session read back is
     * checked again here. The donation's gateway is not: an admin may have
     * changed it while the page was open.
     *
     * @param  array<string, mixed>  $session
     */
    private static function belongs($donation_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');

        return $id !== ''
            && (string) self::meta($donation_id, Orboni_GiveWP_Gateway::META_SESSION) === $id
            && (string) ($session['client_reference_id'] ?? '') === (string) (int) $donation_id
            && Orboni_GiveWP_Gateway::is_site(((array) ($session['metadata'] ?? []))['give_site'] ?? '');
    }

    /**
     * The donation's page that nobody may be paying, as Orboni shows it now:
     * open, nothing paid, within its time, and no coin chosen on it. A coin
     * chosen means an address was shown, and the donor may have sent to it
     * from an exchange; Orboni's page chooses the coin by itself when it
     * offers only one.
     *
     * @param  array<string, mixed>  $session
     */
    private static function untouched($donation_id, array $session)
    {
        return self::belongs($donation_id, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && (int) ($session['expires_at'] ?? 0) > time()
            && array_key_exists('payment', $session) && $session['payment'] === null;
    }

    /**
     * The donation's page, nothing paid on it, with a coin chosen, that
     * Orboni may still complete a payment on: the donor may be paying it.
     *
     * @param  array<string, mixed>  $session
     */
    private static function picking($donation_id, array $session)
    {
        return self::belongs($donation_id, $session) && ($session['payment_status'] ?? '') === 'unpaid'
            && ! empty($session['payment']) && self::payable($session);
    }

    /** @param  array<string, mixed>  $session */
    private static function state(array $session)
    {
        return ($session['id'] ?? '').':'.($session['status'] ?? '').':'.($session['payment_status'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     *
     * @throws Throwable when GiveWP did not do a step
     */
    private static function apply(Donation $donation, array $session, $event = '')
    {
        $donation_id = (int) $donation->id;
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($donation_id, $session)) {
            Orboni_GiveWP_Log::error(sprintf('Donation %d: session %s is not this donation\'s; left alone.', $donation_id, $id), ['donation_id' => $donation_id]);

            return;
        }

        if ($donation->status->getValue() !== DonationStatus::PENDING && self::held_page($donation_id) !== '') {
            // Paid, cancelled, moved by hand or in the trash: nothing holds it from being abandoned any more.
            self::set_meta($donation_id, self::META_HELD, '');
        }

        $step = self::step($donation, $id);
        if ($step !== null) {
            self::follow($donation, $step, $session, $event);

            return;
        }

        if (($session['status'] ?? '') === 'open' && ! empty($session['payment']) && (int) ($session['expires_at'] ?? 0) <= time()) {
            // Held open past its time with a coin chosen: its end as kept is no sooner than it is looked at again ({@see coin_holds()}).
            self::set_meta($donation_id, self::META_EXPIRES, max((int) self::meta($donation_id, self::META_EXPIRES), self::spare_end($session)));
        }

        $state = self::state($session);
        // A page that ran out while the coin chosen on it held the donation is judged again, until the donation is let go.
        $new = (string) self::meta($donation_id, self::META_STATE) !== $state
            || ($state === $id.':expired:unpaid' && self::held_page($donation_id) === $id);
        $status = $donation->status->getValue();

        if ($state !== $id.':complete:paid') {
            if (! $new) {
                return;
            }
            if (in_array($status, self::CLOSED, true)) {
                self::not_waiting($donation, $session);

                return;
            }
            self::unpaid($donation, $session);
        } elseif ($status === DonationStatus::COMPLETE && $donation->gatewayId === Orboni_GiveWP_Gateway::ID
            && (string) $donation->gatewayTransactionId === '' && self::covers($donation, $session)) {
            // No gateway paid it: an admin completed it by hand, as one does who has seen this money.
            // Or 1.0.1 did, and its transaction was not saved.
            if ($new) {
                self::note($donation_id, __('This donation was completed by hand before its Orboni payment was recorded here. Check whether the donor also gave another way before sending anything back.', 'orboni-for-givewp'));
                self::note($donation_id, self::paid_note($session));
            }
            // What follows from completing it was GiveWP's, then.
            self::keep($donation_id, self::META_ACTIONS, self::DONE);
            self::keep($donation_id, self::META_STEP, self::PAYING);
            self::grant($donation_id, $session);

            return;
        } elseif (in_array($status, self::CLOSED, true)) {
            if ($new) {
                self::left_alone($donation, $session);
            }
        } elseif (self::covers($donation, $session)) {
            // Even in a state already kept: 1.0.1 kept it before it completed the donation.
            self::keep($donation_id, self::META_STEP, self::PAYING);
            self::note($donation_id, self::paid_note($session));
            self::grant($donation_id, $session);

            return;
        } elseif ($new) {
            self::processing($donation, self::short_note($donation, $session));
        }

        self::set_meta($donation_id, self::META_STATE, $state);
    }

    /**
     * A session that has not paid its donation.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws Throwable when GiveWP did not change the donation
     */
    private static function unpaid(Donation $donation, array $session)
    {
        $id = (string) $session['id'];
        $status = (string) ($session['status'] ?? '');

        switch ((string) ($session['payment_status'] ?? '')) {
            case 'processing':
                self::processing($donation, __('A payment is on the chain and waiting for confirmations. The donation will be completed by itself once it is final.', 'orboni-for-givewp'));

                return;

            case 'partially_paid':
                self::processing($donation, $status === 'expired'
                    ? sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. Orboni will not complete this donation: change its amount to what arrived and complete it, or send the money back to the donor.', 'orboni-for-givewp'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    )
                    : sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('Partly paid so far: %1$s of %2$s. The payment page asks the donor for the rest.', 'orboni-for-givewp'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    ));

                return;

            case 'held':
                self::processing($donation, sprintf(
                    /* translators: %s: why Orboni held the payment, e.g. "late" or "overpaid" */
                    __('The money is in your wallet but held for your review in the Orboni dashboard (reason: %s). Accept it there and this donation is completed.', 'orboni-for-givewp'),
                    (string) ($session['review_reason'] ?? '—')
                ));

                return;

            case 'unpaid':
                break;

            default:
                return;
        }

        // Judged by the page as just read: its state as last applied only says what money was on it.
        $current = $donation->status->getValue();
        [$was_id, , $was] = explode(':', (string) self::meta($donation->id, self::META_STATE)) + ['', '', ''];
        // `paid`: a payment short of the donation's amount, which did not complete it (it has no step).
        $vanished = $was_id === $id && in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true);
        // Processing is this plugin's for money on the page: with none there now, the donation is let go as one whose page runs out unpaid.
        $held = $vanished && $current === DonationStatus::PROCESSING;
        $said = $vanished ? sprintf(
            /* translators: %s: Orboni checkout session id */
            __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-givewp'),
            $id
        ) : '';

        $coin = $status === 'expired' && ($current === DonationStatus::PENDING || $held) ? self::coin_holds($donation, $session) : 0;
        if ($coin > 0) {
            // A coin chosen on it: the donor may have sent the payment from an exchange. Abandoned an hour after its end, if nothing comes.
            if ($held) {
                self::move($donation, DonationStatus::PENDING, $said.' '.__('The donation waits for its payment again.', 'orboni-for-givewp'));
            } elseif ($vanished) {
                self::note($donation->id, $said);
            }
            if (self::held_page($donation->id) !== $id) {
                Orboni_GiveWP_Log::info(sprintf('Donation %d: session %s ran out unpaid with a coin chosen on it; it is not abandoned until an hour after its end.', $donation->id, $id), ['donation_id' => $donation->id]);
                self::note($donation->id, sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('The Orboni payment page %s ran out with nothing paid, but a coin was chosen on it, so the donation is not abandoned yet: the donor may have sent the payment from an exchange, which can take a while to be seen. If nothing arrives on it, the donation is abandoned an hour after the page\'s end.', 'orboni-for-givewp'),
                    $id
                ));
            }
            self::set_meta($donation->id, self::META_HELD, ['page' => $id, 'ends' => $coin]);
            self::add_check($donation->id, max(self::spare_look($coin), time() + MINUTE_IN_SECONDS));
        } elseif ($status === 'expired' && ($current === DonationStatus::PENDING || $held)) {
            self::move($donation, DonationStatus::ABANDONED, $vanished
                ? $said.' '.__('The payment page has run out, so the donation was abandoned, as one whose page runs out unpaid is; a payment that still arrives on the page completes it.', 'orboni-for-givewp')
                : __('The Orboni payment page expired with nothing paid.', 'orboni-for-givewp'));
        } elseif ($held) {
            self::move($donation, DonationStatus::PENDING, $said.' '.__('The donation waits for its payment again.', 'orboni-for-givewp'));
        } elseif ($vanished) {
            self::note($donation->id, $said);
        }
        if ($vanished) {
            self::alert($donation->id, 'vanished:'.$id.':'.$was, $said);
        }
        if ($coin === 0 && self::held_page($donation->id) !== '') {
            self::set_meta($donation->id, self::META_HELD, '');
        }
    }

    /**
     * The donation's page ran out with nothing paid, but a coin was chosen
     * on it: an address was shown, and a transfer sent from an exchange may
     * not be seen yet, so the donation is not abandoned until an hour after
     * its end (COIN_SECONDS). The end is the latest known: kept when the page
     * was made or when it held the donation, or Orboni's.
     *
     * @param  array<string, mixed>  $session  as just read: run out, nothing paid
     * @return int that end while the coin holds the donation, 0 otherwise
     */
    private static function coin_holds(Donation $donation, array $session)
    {
        $id = (string) ($session['id'] ?? '');
        $kept = self::meta($donation->id, self::META_HELD);
        $ends = max((int) self::meta($donation->id, self::META_EXPIRES), (int) ($session['expires_at'] ?? 0),
            is_array($kept) && (string) ($kept['page'] ?? '') === $id ? (int) ($kept['ends'] ?? 0) : 0);

        return ! empty($session['payment']) && (string) ($session['payment_status'] ?? '') === 'unpaid'
            && empty($session['closed_at']) && empty($session['needs_review']) && $ends + self::COIN_SECONDS > time() ? $ends : 0;
    }

    /** The page a coin chosen held from being abandoned, to be judged again; an empty string when none. */
    private static function held_page($donation_id)
    {
        $kept = self::meta($donation_id, self::META_HELD);

        return is_array($kept) ? (string) ($kept['page'] ?? '') : '';
    }

    /**
     * Whether a page asks exactly what the donation comes to now: its amount
     * may have been changed by hand after the page was opened, up or down.
     *
     * @param  array<string, mixed>  $session
     */
    public static function asks_due($donation_id, array $session)
    {
        $donation = Donation::find((int) $donation_id);
        if (! $donation instanceof Donation) {
            return false;
        }
        $currency = strtoupper((string) $donation->amount->getCurrency()->getCode());

        return strtoupper((string) ($session['currency'] ?? '')) === $currency
            && (int) ($session['amount_total'] ?? 0) === Orboni_GiveWP_Gateway::minor($donation->amount->formatToDecimal(), $currency);
    }

    /**
     * Whether the payment covers the donation: its amount may have been
     * changed by hand after the page was opened.
     *
     * @param  array<string, mixed>  $session
     */
    private static function covers(Donation $donation, array $session)
    {
        $currency = strtoupper((string) $donation->amount->getCurrency()->getCode());

        return strtoupper((string) ($session['currency'] ?? '')) === $currency
            && (int) ($session['amount_total'] ?? 0) >= Orboni_GiveWP_Gateway::minor($donation->amount->formatToDecimal(), $currency);
    }

    /** @param  array<string, mixed>  $session */
    private static function short_note(Donation $donation, array $session)
    {
        $currency = strtoupper((string) $donation->amount->getCurrency()->getCode());

        return sprintf(
            /* translators: 1: the amount the session asked, with its currency, 2: the donation's amount, with its currency */
            __('Orboni completed a payment of %1$s, but this donation is for %2$s. Check it before completing it.', 'orboni-for-givewp'),
            Orboni_GiveWP_Gateway::format_minor((int) ($session['amount_total'] ?? 0), (string) ($session['currency'] ?? '')),
            Orboni_GiveWP_Gateway::format_minor(Orboni_GiveWP_Gateway::minor($donation->amount->formatToDecimal(), $currency), $currency)
        );
    }

    /**
     * Money on its way, held for review or part paid on the page of a
     * donation that no longer waits for it (completed by hand, refunded,
     * revoked or in the trash): left as it is, with a note when that money
     * is first seen, and one email to the site's admin when something is to
     * be done (held, or part paid that will not complete it). Part paid on
     * the open page of a donation completed by hand with no transaction is
     * said as such: the page asks for the rest, and a payment in full there
     * is recorded as its payment. When that money then leaves the chain or
     * never confirms, a note says so, with one email, and how the donation
     * stands. Its state is kept, so the note is not written again.
     *
     * @param  array<string, mixed>  $session
     */
    private static function not_waiting(Donation $donation, array $session)
    {
        $donation_id = (int) $donation->id;
        $id = (string) $session['id'];
        $payment = (string) ($session['payment_status'] ?? '');
        $status = $donation->status->getValue();
        $label = DonationStatus::labels()[$status] ?? $status;
        // Completed by hand, with no transaction: a payment in full on its page is still recorded as its own ({@see apply()}).
        $waits = $status === DonationStatus::COMPLETE && $donation->gatewayId === Orboni_GiveWP_Gateway::ID && (string) $donation->gatewayTransactionId === '';
        // Refunded, revoked or in the trash: a donation nobody is to be paid for any more.
        $done = $status !== DonationStatus::COMPLETE;
        [$was_id, $was_status, $was] = explode(':', (string) self::meta($donation_id, self::META_STATE)) + ['', '', ''];
        if ($payment === 'unpaid' && $was_id === $id && self::has_money(['payment_status' => $was])) {
            // What was on the page left the chain or never confirmed: said, and nothing more to look for there.
            $said = sprintf(
                /* translators: %s: Orboni checkout session id */
                __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-givewp'),
                $id
            ).' '.($waits
                ? __('Nothing was recorded for it on this donation.', 'orboni-for-givewp')
                : __('This donation does not wait for it: nothing is to be sent back for it.', 'orboni-for-givewp'));
            self::note($donation_id, $said);
            self::alert($donation_id, 'vanished:'.$id.':'.$was, $said);
        }
        $kind = static function ($status, $payment) use ($waits) {
            switch ($payment) {
                case 'processing':
                    return 'moving';
                case 'held':
                    return 'held';
                case 'partially_paid':
                    return $status === 'open' && $waits ? 'asks' : 'back';
            }

            return '';
        };
        $now = $kind((string) ($session['status'] ?? ''), $payment);
        // Said once a kind: part paid while the page was open, then when it closed, is said again only when it changes what to do.
        if ($now !== '' && ($was_id !== $id || $kind($was_status, $was) !== $now)) {
            if ($now === 'moving' && $waits) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the donation's status, e.g. "Completed" */
                    __('A payment is on its way to Orboni payment page %1$s of this donation, which is already %2$s. If it completes in full, it is recorded as this donation\'s payment.', 'orboni-for-givewp'),
                    $id,
                    $label
                );
            } elseif ($now === 'moving' && $done) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the donation's status, e.g. "Refunded" */
                    __('A payment is on its way to Orboni payment page %1$s of this donation, which is already %2$s. It does not complete this donation: once it is final, a note here says so.', 'orboni-for-givewp'),
                    $id,
                    $label
                );
            } elseif ($now === 'moving') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the donation's status, e.g. "Completed" */
                    __('A payment is on its way to Orboni payment page %1$s of this donation, which is already %2$s. The donation is left as it is: if that payment completes, check whether the donor also gave another way before sending anything back.', 'orboni-for-givewp'),
                    $id,
                    $label
                );
            } elseif ($now === 'held' && $waits) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the donation's status, e.g. "Completed", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this donation, which is already %2$s: %3$s, held for your review in the Orboni dashboard. Accepted there, it is recorded as this donation\'s payment.', 'orboni-for-givewp'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'held' && $done) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the donation's status, e.g. "Refunded", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this donation, which is already %2$s: %3$s, held for your review in the Orboni dashboard. This donation no longer waits for a payment: decide there, and send it back to the donor from your wallet.', 'orboni-for-givewp'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'held') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the donation's status, e.g. "Completed", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this donation, which is already %2$s: %3$s, held for your review in the Orboni dashboard. The donation is left as it is: decide there, and send it back to the donor from your wallet if they gave twice.', 'orboni-for-givewp'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'asks') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the donation's status, e.g. "Completed", 3: the amount received, 4: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this donation, which is already %2$s: %3$s of %4$s. The page asks the donor for the rest, and a payment in full there is recorded as this donation\'s payment: nothing is to be sent back yet.', 'orboni-for-givewp'),
                    $id,
                    $label,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the donation's status, e.g. "Refunded", 3: the amount received, 4: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this donation, which is already %2$s: %3$s of %4$s. The donation is left as it is: send it back to the donor from your wallet.', 'orboni-for-givewp'),
                    $id,
                    $label,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            }
            self::note($donation_id, $text);
            Orboni_GiveWP_Log::error(sprintf('Donation %d: money %s on session %s while it was %s.', $donation_id, $payment, $id, $status), ['donation_id' => $donation_id]);
            if ($now === 'held' || $now === 'back') {
                self::alert($donation_id, 'not_waiting:'.$id.':'.$now, $text);
            }
        }
        self::set_meta($donation_id, self::META_STATE, self::state($session));
    }

    /**
     * Money arrived for a donation that is not waiting for it: completed
     * another way, or refunded, revoked or put in the trash by an admin.
     *
     * @param  array<string, mixed>  $session
     */
    private static function left_alone(Donation $donation, array $session)
    {
        $text = sprintf(
            /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the donation's status, e.g. "Refunded" */
            __('Orboni shows session %1$s paid in full (%2$s received), but this donation is already %3$s. It was left as it is: check whether the donor also gave another way before sending anything back.', 'orboni-for-givewp'),
            (string) $session['id'],
            self::money($session, 'amount_received'),
            $donation->status->label()
        );
        if ($donation->status->getValue() !== DonationStatus::COMPLETE) {
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the donation's status, e.g. "Refunded" */
                __('Orboni shows session %1$s paid in full (%2$s received), but this donation is already %3$s. It was left as it is: send the money back to the donor from your wallet, or record the payment by hand.', 'orboni-for-givewp'),
                (string) $session['id'],
                self::money($session, 'amount_received'),
                $donation->status->label()
            );
        }
        self::note($donation->id, $text);
        Orboni_GiveWP_Log::error(sprintf('Donation %d: session %s was paid while it was %s.', $donation->id, $session['id'], $donation->status->getValue()), ['donation_id' => $donation->id]);
        self::alert($donation->id, 'alone:'.$session['id'], $text);
    }

    /**
     * What is left of a paid donation, each read back: its transaction
     * first, since GiveWP does not say when it could not save it with the
     * status; its status, on which GiveWP runs its actions; and those
     * actions, if it did not get to them. Actions that began are not run
     * again, since what they had done would be done twice: when another
     * plugin stops them, the receipt, which comes after them, is sent and a
     * note tells the charity.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws Throwable when one of them is still not done
     */
    private static function grant($donation_id, array $session)
    {
        $id = (string) $session['id'];
        self::save($donation_id, static function (Donation $donation) use ($id) {
            $donation->gatewayTransactionId = $id;
            $donation->gatewayId = Orboni_GiveWP_Gateway::ID;
        }, static function (Donation $donation) use ($id) {
            return (string) $donation->gatewayTransactionId === $id && $donation->gatewayId === Orboni_GiveWP_Gateway::ID;
        });

        $again = self::meta($donation_id, self::META_STEP) === self::PAYING_AGAIN && (string) self::meta($donation_id, self::COMPLETED) !== '';
        // GiveWP adds a donation to its totals whenever it is completed: here only if it was taken off them.
        $counts = $again ? has_action('give_update_payment_status', 'give_complete_purchase') : false;
        if ($counts !== false) {
            remove_action('give_update_payment_status', 'give_complete_purchase', $counts);
        }
        try {
            self::set_status($donation_id, DonationStatus::COMPLETE);
        } finally {
            if ($counts !== false) {
                add_action('give_update_payment_status', 'give_complete_purchase', $counts, 3);
            }
        }
        if ($counts !== false && self::meta($donation_id, self::META_COUNTED) === self::NOT_COUNTED) {
            // Marked first: counted twice would be worse than not at all.
            self::keep($donation_id, self::META_COUNTED, self::COUNTED);
            try {
                give_complete_purchase($donation_id, DonationStatus::COMPLETE, DonationStatus::REVOKED);
            } catch (Throwable $e) {
                self::log_stopped($donation_id, $e);
            }
            self::forget($donation_id);
        }

        if (self::meta($donation_id, self::META_ACTIONS) === '' && (string) self::meta($donation_id, self::COMPLETED) === ''
            && has_action('give_update_payment_status', 'give_complete_purchase') !== false) {
            // Another plugin stopped it before GiveWP's own turn.
            try {
                give_complete_purchase($donation_id, DonationStatus::COMPLETE, DonationStatus::PENDING);
            } catch (Throwable $e) {
                self::log_stopped($donation_id, $e);
            }
            self::forget($donation_id);
        }

        $actions = self::meta($donation_id, self::META_ACTIONS);
        if ($actions === self::BEGUN || $actions === self::RECEIPT) {
            self::after_stopped_actions($donation_id, $actions);
        }

        self::settle($donation_id, self::PAID, $session);
        Orboni_GiveWP_Log::info(sprintf('Donation %d: paid by session %s.', $donation_id, $id), ['donation_id' => $donation_id]);
    }

    /**
     * GiveWP's last steps for a completed donation, after its actions
     * stopped before their end: its date, which stops it running them again,
     * and the receipt, unless it went already or the site has switched it
     * off by unhooking it. Once.
     *
     * @throws RuntimeException when that was not saved
     */
    private static function after_stopped_actions($donation_id, $actions)
    {
        if ((string) self::meta($donation_id, self::COMPLETED) === '') {
            // It saves the date after it counts the donation.
            self::keep($donation_id, self::META_COUNTED, self::NOT_COUNTED);
            self::keep($donation_id, self::COMPLETED, current_time('mysql'));
        }
        self::keep($donation_id, self::META_ACTIONS, self::DONE);
        self::note($donation_id, __('Another plugin, or the server, stopped GiveWP while it was completing this donation. What it had begun is not run again, so that nothing is done twice: check that the donor has the receipt, and what your other plugins do for a donation. GiveWP\'s totals may not include it; they can be recounted under Donations → Tools → Data.', 'orboni-for-givewp'));
        Orboni_GiveWP_Log::error(sprintf('Donation %d: GiveWP\'s actions for it stopped before their end.', $donation_id), ['donation_id' => $donation_id]);

        if ($actions === self::BEGUN && has_action('give_complete_donation', 'give_trigger_donation_receipt') !== false) {
            give_trigger_donation_receipt($donation_id);
        }
    }

    /**
     * A donation taken back goes off GiveWP's totals, as when an admin
     * revokes it: once. GiveWP's own function for that lowers them again
     * each time it is tried, even when the status could not be saved.
     *
     * @throws RuntimeException when that could not be marked
     */
    private static function uncount($donation_id)
    {
        if ((string) self::meta($donation_id, self::COMPLETED) === '' || self::meta($donation_id, self::META_COUNTED) === self::NOT_COUNTED) {
            return;
        }

        // Marked first: taken off twice would be worse than not at all.
        self::keep($donation_id, self::META_COUNTED, self::NOT_COUNTED);
        try {
            $payment = new Give_Payment($donation_id);
            give_undo_donation($donation_id);
            give_decrease_total_earnings($payment->total);
            if (! empty($payment->customer_id)) {
                $donor = new Give_Donor($payment->customer_id);
                $donor->decrease_value($payment->total);
                $donor->decrease_donation_count();
            }
            give_delete_donation_stats();
        } catch (Throwable $e) {
            self::log_stopped($donation_id, $e);
        }
    }

    private static function log_stopped($donation_id, Throwable $e)
    {
        Orboni_GiveWP_Log::error(sprintf('Donation %d: another plugin stopped what follows from its change: %s', $donation_id, $e->getMessage()), ['donation_id' => $donation_id]);
    }

    /**
     * A change to the donation, read back. GiveWP saves it before it runs
     * what follows, so a failure after that is another plugin's and is only
     * logged.
     *
     * @param  callable(Donation): void  $change
     * @param  callable(Donation): bool  $done  whether the donation, as the database has it, has that change
     * @return Donation
     *
     * @throws Throwable when it was not saved
     */
    private static function save($donation_id, callable $change, callable $done)
    {
        $donation = self::fresh($donation_id);
        if ($donation && ! $done($donation)) {
            $change($donation);
            $failed = null;
            try {
                $donation->save();
            } catch (Throwable $e) {
                $failed = $e;
            }
            $donation = self::fresh($donation_id);
            if ($failed !== null) {
                if (! $donation || ! $done($donation)) {
                    throw $failed;
                }
                self::log_stopped($donation_id, $failed);
            }
        }
        if (! $donation || ! $done($donation)) {
            throw new RuntimeException('GiveWP did not save the donation.');
        }

        return $donation;
    }

    /** @return Donation with that status in the database @throws Throwable when it has another */
    private static function set_status($donation_id, $status)
    {
        return self::save($donation_id, static function (Donation $donation) use ($status) {
            $donation->status = new DonationStatus($status);
        }, static function (Donation $donation) use ($status) {
            return $donation->status->getValue() === $status;
        });
    }

    /**
     * Paid, or taken back, all of it: read again for two days.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when the step was not saved
     */
    private static function settle($donation_id, $step, array $session)
    {
        self::keep($donation_id, self::META_STEP, $step);
        self::set_meta($donation_id, self::META_STATE, self::state($session));
        self::schedule_at($donation_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
    }

    /**
     * How far the session's payment got, or null before it paid the
     * donation. A donation paid before 1.0.2 has no step: what it shows
     * tells, and an empty string is one an admin moved.
     */
    private static function step(Donation $donation, $id)
    {
        $step = (string) self::meta($donation->id, self::META_STEP);
        if ($step !== '') {
            return $step;
        }
        if ((string) $donation->gatewayTransactionId !== $id) {
            return null;
        }

        $status = $donation->status->getValue();
        if ($status === DonationStatus::COMPLETE || $status === DonationStatus::REFUNDED) {
            return self::PAID;
        }

        return $status === DonationStatus::REVOKED && (string) self::meta($donation->id, self::META_STATE) !== $id.':complete:paid' ? self::REVERSED_STEP : '';
    }

    /**
     * A donation its session paid: the rest of a step that failed, and its
     * money gone or back.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws Throwable when GiveWP did not do a step
     */
    private static function follow(Donation $donation, $step, array $session, $event)
    {
        $donation_id = (int) $donation->id;
        $id = (string) $session['id'];
        $state = self::state($session);
        $paid_here = $state === $id.':complete:paid';
        $new = (string) self::meta($donation_id, self::META_STATE) !== $state;
        $status = $donation->status->getValue();

        $left = ! $paid_here && ($event === self::REVERSED || ($session['review_reason'] ?? '') === 'reversed');
        $grant = $paid_here && in_array($step, [self::PAYING, self::PAYING_AGAIN, self::REVERSING, self::REVERSED_STEP], true);
        $take_back = ! $paid_here && ($step === self::REVERSING || ($left && in_array($step, [self::PAYING, self::PAYING_AGAIN, self::PAID], true)));
        // Refunded, put in the trash or moved elsewhere by an admin meanwhile: theirs.
        $ours = $step !== '' && ($status === DonationStatus::COMPLETE
            || ($step === self::PAYING && ! in_array($status, self::CLOSED, true))
            || (in_array($step, [self::PAYING_AGAIN, self::REVERSING, self::REVERSED_STEP], true) && $status === DonationStatus::REVOKED));

        if (! $ours) {
            // Money that came back, or left, is said, before anyone sends back what never came.
            if ($grant && $new) {
                self::left_alone($donation, $session);
                self::set_meta($donation_id, self::META_STATE, $state);
            } elseif ($left && $new) {
                self::note($donation_id, sprintf(
                    /* translators: %s: the amount still counted as received, with its currency */
                    __('Orboni reports that money which paid this donation left the chain (a reorganisation or a double spend); %s still counts as received. The donation was left as it is.', 'orboni-for-givewp'),
                    self::money($session, 'amount_received')
                ));
                self::set_meta($donation_id, self::META_STATE, $state);
                Orboni_GiveWP_Log::error(sprintf('Donation %d: payment reversed on session %s, the donation left as it is.', $donation_id, $id), ['donation_id' => $donation_id]);
            }
        } elseif ($grant) {
            if ($step === self::REVERSING || $step === self::REVERSED_STEP) {
                if ($status === DonationStatus::COMPLETE && self::meta($donation_id, self::META_COUNTED) === self::NOT_COUNTED) {
                    // An admin completed it meanwhile, and GiveWP counted it then.
                    self::keep($donation_id, self::META_COUNTED, self::COUNTED);
                }
                self::keep($donation_id, self::META_STEP, self::PAYING_AGAIN);
                self::note($donation_id, sprintf(
                    /* translators: %s: Orboni session id */
                    __('Orboni shows session %s paid in full again: the donation is completed again.', 'orboni-for-givewp'),
                    $id
                ));
            }
            self::grant($donation_id, $session);
        } elseif ($take_back) {
            if ($step !== self::REVERSING) {
                self::keep($donation_id, self::META_STEP, self::REVERSING);
                self::note($donation_id, sprintf(
                    /* translators: %s: the amount still counted as received, with its currency */
                    __('Orboni reports that money which paid this donation left the chain (a reorganisation or a double spend); %s still counts as received. It is completed again once the Orboni dashboard shows it paid.', 'orboni-for-givewp'),
                    self::money($session, 'amount_received')
                ));
                Orboni_GiveWP_Log::error(sprintf('Donation %d: payment reversed on session %s.', $donation_id, $id), ['donation_id' => $donation_id]);
            }
            self::set_status($donation_id, DonationStatus::REVOKED);
            self::uncount($donation_id);
            self::settle($donation_id, self::REVERSED_STEP, $session);
        }

        if ($event === self::EXTRA) {
            $text = sprintf(
                /* translators: %s: the amount received in all, with its currency */
                __('More money arrived after this donation was paid: %s received in all. Orboni does not complete a donation twice; send the difference back from your wallet if the donor asks.', 'orboni-for-givewp'),
                self::money($session, 'amount_received')
            );
            self::note($donation_id, $text);
            self::alert($donation_id, 'extra:'.$id, $text);
        }
    }

    /**
     * The donation's status, if it changes, then a note.
     *
     * @throws Throwable when GiveWP did not change it
     */
    private static function move(Donation $donation, $status, $note)
    {
        self::set_status((int) $donation->id, $status);
        self::note($donation->id, $note);
    }

    /**
     * Processing, then a note: money arrived, or is on its way, that does
     * not complete the donation yet. A donation that was cancelled (by an
     * admin, or by the donor's back link) is left so, with the note: a read
     * does not undo a cancel. A payment Orboni completes in full still
     * completes it.
     *
     * @throws Throwable when GiveWP did not change it
     */
    private static function processing(Donation $donation, $note)
    {
        if ($donation->status->getValue() !== DonationStatus::CANCELLED) {
            self::move($donation, DonationStatus::PROCESSING, $note);

            return;
        }

        self::note($donation->id, $note.' '.__('The donation was cancelled, and is left so; a payment Orboni completes in full still completes it.', 'orboni-for-givewp'));
    }

    /** A note is for people: one that could not be saved stops nothing. */
    public static function note($donation_id, $content)
    {
        try {
            DonationNote::create(['donationId' => (int) $donation_id, 'content' => $content]);
        } catch (Throwable $e) {
            Orboni_GiveWP_Log::error(sprintf('Donation %d: a note was not saved (%s): %s', $donation_id, $e->getMessage(), $content), ['donation_id' => $donation_id]);
        }
    }

    /** "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…." @param  array<string, mixed>  $session */
    private static function paid_note(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.__('(test payment)', 'orboni-for-givewp') : '';
        $late = ! empty($session['paid_late']) ? ' '.__('It arrived after the payment page expired.', 'orboni-for-givewp') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency, 5: session id */
                __('Paid with %1$s %2$s on %3$s (%4$s) through Orboni, session %5$s.', 'orboni-for-givewp'),
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::CHAIN_NAMES[(string) ($payment['chain'] ?? '')] ?? ucfirst((string) ($payment['chain'] ?? '')),
                self::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return sprintf(
            /* translators: 1: the amount, with its currency, 2: session id */
            __('Paid %1$s through Orboni, session %2$s.', 'orboni-for-givewp'),
            self::money($session, 'amount_received'),
            (string) $session['id']
        ).$test.$late;
    }

    /**
     * One of the session's decimal amounts with its currency: "25.00 EUR", "1500 JPY".
     *
     * @param  array<string, mixed>  $session
     */
    private static function money(array $session, $field)
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), Orboni_GiveWP_Gateway::decimals($currency), '.', '').' '.$currency;
    }
}
