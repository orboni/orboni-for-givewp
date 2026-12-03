<?php

defined('ABSPATH') || exit;

/**
 * `POST /wp-json/orboni-givewp/v1/webhook`: Orboni's events for this site,
 * from a live endpoint or a test one. The signature is checked against
 * either signing secret, the event matched to its donation, and the session
 * read back from Orboni before anything changes — the donation follows the
 * session as it is now, never an old event's copy of it.
 *
 * Answers: 200 for an event whose donation follows it now, or one that is
 * not this site's (Orboni sends every event of a project to each of its
 * endpoints, and a non-2xx would be sent again for days); 401 for a bad
 * signature; 400 for a body that is no event; 503 while the site cannot do
 * it (no signing secret saved, Orboni not answering, the donation busy, or
 * GiveWP failed at a step) — Orboni sends it again later.
 */
class Orboni_GiveWP_Webhook
{
    /** Apart from the other Orboni plugins' routes: a site may run several. */
    public const ROUTE_NAMESPACE = 'orboni-givewp/v1';

    public const ROUTE = '/webhook';

    public static function register()
    {
        add_action('rest_api_init', static function () {
            register_rest_route(self::ROUTE_NAMESPACE, self::ROUTE, [
                'methods' => 'POST',
                'callback' => [self::class, 'handle'],
                // Orboni's server, not a signed-in user: the signature is the check.
                'permission_callback' => '__return_true',
            ]);
        });
    }

    public static function url()
    {
        return rest_url(self::ROUTE_NAMESPACE.self::ROUTE);
    }

    public static function handle(WP_REST_Request $request)
    {
        $secrets = Orboni_GiveWP_Settings::webhook_secrets();
        if ($secrets === []) {
            return self::answer(503, 'not_configured');
        }

        $body = (string) $request->get_body();
        $header = $request->get_header('webhook_signature');
        $signed = false;
        foreach ($secrets as $secret) {
            $signed = $signed || Orboni_GiveWP_Signature::verify($secret, $body, $header);
        }
        if (! $signed) {
            Orboni_GiveWP_Log::error('Webhook refused: the signature matches neither signing secret saved on this site.');

            return self::answer(401, 'bad_signature');
        }

        $event = json_decode($body, true);
        if (! is_array($event) || ! is_string($event['type'] ?? null) || ! is_array($event['data']['object'] ?? null)) {
            return self::answer(400, 'bad_event');
        }

        $type = $event['type'];
        $object = $event['data']['object'];
        if (strpos($type, 'checkout.session.') !== 0) {
            return self::answer(200, 'ignored');
        }

        $id = (string) ($object['id'] ?? '');
        $reference = (string) ($object['client_reference_id'] ?? '');
        $site = (string) (((array) ($object['metadata'] ?? []))['give_site'] ?? '');
        if (preg_match(Orboni_GiveWP_Api::SESSION_ID, $id) !== 1 || ! ctype_digit($reference) || $site !== Orboni_GiveWP_Gateway::site_key()) {
            // Another site's, or a payment link's: not ours to act on.
            return self::answer(200, 'ignored');
        }

        $donation_id = (int) $reference;
        try {
            $known = Orboni_GiveWP_Sync::knows($donation_id, $id);
        } catch (Throwable $e) {
            Orboni_GiveWP_Log::error(sprintf('Webhook %s, donation %d: %s', $type, $donation_id, $e->getMessage()), ['donation_id' => $donation_id]);

            return self::answer(503, 'failed');
        }
        if (! $known) {
            Orboni_GiveWP_Log::info(sprintf('Webhook %s for session %s: no donation on this site has it.', $type, $id));

            return self::answer(200, 'ignored');
        }
        if (Orboni_GiveWP_Settings::key_for_session($id) === '') {
            return self::answer(503, 'not_configured');
        }

        [$result] = Orboni_GiveWP_Sync::sync($donation_id, $type, (string) ($event['id'] ?? ''));
        Orboni_GiveWP_Log::info(sprintf('Webhook %s, donation %d: %s.', $type, $donation_id, $result), ['donation_id' => $donation_id]);

        switch ($result) {
            case 'applied':
                return self::answer(200, 'received');
            case 'duplicate':
                return self::answer(200, 'duplicate');
            case 'none':
            case 'gone':
                // No such donation, or Orboni has no such session for the key of its mode: never more so.
                return self::answer(200, 'ignored');
            default:
                return self::answer(503, $result);
        }
    }

    private static function answer($code, $result)
    {
        return new WP_REST_Response(['result' => $result], $code);
    }
}
