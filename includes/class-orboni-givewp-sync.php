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
 * - on its way (processing) → Processing, and back to Pending if that
 *   payment is gone; short of the amount (partially_paid) or held for the
 *   charity's review (held) → Processing, with a note saying what happened
 *   and what to do;
 * - expired with nothing paid → Abandoned, while the donation still waits;
 * - the donor's "Cancel and go back" with nothing paid → Cancelled;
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

    /** Minutes after the session is made, then after it expires, that it is read back. */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65];

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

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
     * @return array{0: string, 1: array<string, mixed>|null} see {@see locked()}
     */
    public static function sync($donation_id, $event = '', $event_id = '')
    {
        return self::locked((int) $donation_id, static function (Donation $donation, array $session) use ($event) {
            self::apply($donation, $session, $event);

            return $session;
        }, $event_id);
    }

    /**
     * The donor went back from the payment page. With nothing paid it is
     * closed on Orboni, and the donation cancelled if it still waits;
     * otherwise the donation follows the payment.
     *
     * @return array{0: string, 1: array<string, mixed>|null} see {@see locked()}
     */
    public static function give_up($donation_id)
    {
        return self::locked((int) $donation_id, static function (Donation $donation, array $session, Orboni_GiveWP_Api $api) {
            $id = (string) ($session['id'] ?? '');
            if (($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid') {
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    throw new RuntimeException('The payment page could not be closed: '.$closed->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only logged.
                }
                $session = $closed;
            }

            $waits = in_array($donation->status->getValue(), [DonationStatus::PENDING, DonationStatus::ABANDONED], true);
            if (self::state($session) === $id.':expired:unpaid' && $waits && self::belongs($donation, $session)) {
                self::move($donation, DonationStatus::CANCELLED, __('The donor left the Orboni payment page without paying; it was closed.', 'orboni-for-givewp'));
                self::set_meta($donation->id, self::META_STATE, self::state($session));
            } else {
                self::apply($donation, $session);
            }

            return $session;
        });
    }

    /**
     * The donation and its session, read for `$work` with the donation to
     * itself: the webhook, the donor's return and a check can land in the
     * same second, and a session or a donation read before the lock could be
     * older than what another request has applied. A step that fails is
     * logged, and a later call goes on from it; the event is taken only
     * after them all.
     *
     * @param  callable(Donation, array<string, mixed>, Orboni_GiveWP_Api): array<string, mixed>  $work
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken) or `none` (no such donation, or it
     *                                                        has no session); or, to be tried again, `busy`, `unavailable` (Orboni
     *                                                        did not answer, or the key is gone) or `failed`. Then the session,
     *                                                        when it was read.
     */
    private static function locked($donation_id, callable $work, $event_id = '')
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

            $taken = self::meta($donation_id, self::META_EVENTS);
            $taken = is_array($taken) ? $taken : [];
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $api = new Orboni_GiveWP_Api(Orboni_GiveWP_Settings::key_for_session($session_id));
            $read = $api->get_session($session_id);
            if (is_wp_error($read)) {
                Orboni_GiveWP_Log::error(sprintf('Donation %d: could not read session %s: %s', $donation_id, $session_id, $read->get_error_message()), ['donation_id' => $donation_id]);
                self::check_again($donation_id);

                return ['unavailable', null];
            }
            $session = $read;
            $session = $work($donation, $session, $api);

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

    /** Another read-back soon, after one that could not be done; further apart the longer ago the page ended. */
    private static function check_again($donation_id)
    {
        // Not kept before 1.0.2: a page is open for an hour.
        $ends = (int) self::meta($donation_id, self::META_EXPIRES) ?: (int) get_post_time('U', true, $donation_id) + HOUR_IN_SECONDS;
        $past = time() - $ends;
        if ($past >= self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
            return;
        }

        $at = time() + (int) max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $past / 4);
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

    /** A scheduled read-back. */
    public static function check($donation_id)
    {
        $id = (string) self::meta($donation_id, Orboni_GiveWP_Gateway::META_SESSION);
        if ($id !== '' && Orboni_GiveWP_Settings::key_for_session($id) !== '') {
            self::sync((int) $donation_id);
        }
    }

    /**
     * This donation's session: made for it by this site. The webhook checks
     * the same before anything is read back, and a session read back is
     * checked again here. The donation's gateway is not: an admin may have
     * changed it while the page was open.
     *
     * @param  array<string, mixed>  $session
     */
    private static function belongs(Donation $donation, array $session)
    {
        $id = (string) ($session['id'] ?? '');

        return $id !== ''
            && (string) self::meta($donation->id, Orboni_GiveWP_Gateway::META_SESSION) === $id
            && (string) ($session['client_reference_id'] ?? '') === (string) $donation->id
            && (string) (((array) ($session['metadata'] ?? []))['give_site'] ?? '') === Orboni_GiveWP_Gateway::site_key();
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
        if (! self::belongs($donation, $session)) {
            Orboni_GiveWP_Log::error(sprintf('Donation %d: session %s is not this donation\'s; left alone.', $donation_id, $id), ['donation_id' => $donation_id]);

            return;
        }

        $step = self::step($donation, $id);
        if ($step !== null) {
            self::follow($donation, $step, $session, $event);

            return;
        }

        $state = self::state($session);
        $new = (string) self::meta($donation_id, self::META_STATE) !== $state;
        $status = $donation->status->getValue();

        if ($state !== $id.':complete:paid') {
            if (! $new || in_array($status, self::CLOSED, true)) {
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
            self::move($donation, DonationStatus::PROCESSING, self::short_note($donation, $session));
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
                self::move($donation, DonationStatus::PROCESSING, __('A payment is on the chain and waiting for confirmations. The donation will be completed by itself once it is final.', 'orboni-for-givewp'));

                return;

            case 'partially_paid':
                self::move($donation, DonationStatus::PROCESSING, $status === 'expired'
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
                self::move($donation, DonationStatus::PROCESSING, sprintf(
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

        $current = $donation->status->getValue();
        $was = (string) self::meta($donation->id, self::META_STATE);
        $gone = $current === DonationStatus::PROCESSING && in_array($was, [$id.':open:processing', $id.':expired:processing'], true);
        if ($status === 'expired' && ($current === DonationStatus::PENDING || $gone)) {
            self::move($donation, DonationStatus::ABANDONED, __('The Orboni payment page expired with nothing paid.', 'orboni-for-givewp'));
        } elseif ($gone) {
            self::move($donation, DonationStatus::PENDING, __('The payment that was on its way is no longer on the chain: nothing is paid yet.', 'orboni-for-givewp'));
        }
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
     * Money arrived for a donation that is not waiting for it: completed
     * another way, or refunded, revoked or put in the trash by an admin.
     *
     * @param  array<string, mixed>  $session
     */
    private static function left_alone(Donation $donation, array $session)
    {
        self::note($donation->id, sprintf(
            /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the donation's status, e.g. "Refunded" */
            __('Orboni shows session %1$s paid in full (%2$s received), but this donation is already %3$s. It was left as it is: check whether the donor also gave another way before sending anything back.', 'orboni-for-givewp'),
            (string) $session['id'],
            self::money($session, 'amount_received'),
            $donation->status->label()
        ));
        Orboni_GiveWP_Log::error(sprintf('Donation %d: session %s was paid while it was %s.', $donation->id, $session['id'], $donation->status->getValue()), ['donation_id' => $donation->id]);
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
            self::note($donation_id, sprintf(
                /* translators: %s: the amount received in all, with its currency */
                __('More money arrived after this donation was paid: %s received in all. Orboni does not complete a donation twice; send the difference back from your wallet if the donor asks.', 'orboni-for-givewp'),
                self::money($session, 'amount_received')
            ));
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
