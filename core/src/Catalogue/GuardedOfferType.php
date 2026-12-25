<?php

declare(strict_types=1);

namespace Modulento\Core\Catalogue;

use Modulento\Core\App;

/**
 * An OfferType that also implements this can refuse that a provider
 * deletes an offer others rely on at the moment, such as an auction with
 * bids. Optional: offers of any other type can always be deleted.
 */
interface GuardedOfferType
{
    /** @return string|null language key of the reason the offer has to stay, null if it may be deleted */
    public function deleteProblem(int $offerId, App $app): ?string;
}
