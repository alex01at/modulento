<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Modulento\Core\Payment\Payments;

/** The headers every answer of the website carries (public/index.php). */
final class SecurityHeaders
{
    /**
     * @param bool $framed lets the site itself - nobody else - show this answer in a frame: for the
     *                     preview of a draft (App::useDraft()), sent again over the strict ones
     */
    public static function send(bool $framed = false): void
    {
        header('X-Frame-Options: ' . ($framed ? 'SAMEORIGIN' : 'DENY'));
        header('Content-Security-Policy: ' . self::contentPolicy($framed));
    }

    public static function contentPolicy(bool $framed = false): string
    {
        // form-action also covers where a submitted form is redirected to (in
        // Chromium-based browsers), and paying or connecting an account starts with
        // a form of this site that answers with a redirect to the payment service.
        // Hence their hosts - the ones Payments itself accepts as a target, so there
        // is one place for them, not two that could drift apart.
        $paymentHosts = array_map(fn (string $host): string => 'https://' . $host, [...Payments::STRIPE_CHECKOUT_HOSTS, ...Payments::STRIPE_CONNECT_HOSTS, ...Payments::PAYPAL_HOSTS]);

        return "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; frame-ancestors " . ($framed ? "'self'" : "'none'")
            . "; base-uri 'self'; form-action 'self' " . implode(' ', $paymentHosts);
    }
}
