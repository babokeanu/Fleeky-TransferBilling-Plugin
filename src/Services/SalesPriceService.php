<?php

namespace FleekyTransferBilling\Services;

use Plenty\Modules\Item\Variation\Contracts\VariationRepositoryContract;
use Plenty\Modules\Item\VariationSalesPrice\Contracts\VariationSalesPriceRepositoryContract;

/**
 * Sales prices and master data of variations, read-only (spec 5.3, 7.3).
 *
 * - VariationSalesPriceRepositoryContract::show(int $salesPriceId, int $variationId): VariationSalesPrice, field price
 *   (Modules/Item/VariationSalesPrice/...:22-25, Models/VariationSalesPrice.php: price). A variation without this sales
 *   price throws (UNVERIFIED which exception) → price null with the error, which means ZERO_PRICE.
 * - VariationRepositoryContract::findById(int $variationId): Variation with number, name, storageCosts, purchasePrice
 *   (Modules/Item/Variation/Models/Variation.php:31, :85, :113, :41).
 *
 * Results are cached per run (clearCache()); a price is read once per variation and sales price ID.
 */
class SalesPriceService
{
    /** @var VariationRepositoryContract */
    private $variations;
    /** @var VariationSalesPriceRepositoryContract */
    private $salesPrices;
    /** @var Unguarded */
    private $unguarded;
    /** @var array */
    private $variationCache = [];
    /** @var array */
    private $priceCache = [];

    public function __construct(VariationRepositoryContract $variations, VariationSalesPriceRepositoryContract $salesPrices, Unguarded $unguarded)
    {
        $this->variations = $variations;
        $this->salesPrices = $salesPrices;
        $this->unguarded = $unguarded;
    }

    public function clearCache()
    {
        $this->variationCache = [];
        $this->priceCache = [];
    }

    /**
     * @return array id, itemId, number, name, storageCosts, purchasePrice, error (null if read)
     */
    public function variation(int $variationId): array
    {
        if (isset($this->variationCache[$variationId])) {
            return $this->variationCache[$variationId];
        }
        $outcome = null;
        $outer = null;
        try {
            $this->unguarded->run(function () use ($variationId, &$outcome) {
                try {
                    $outcome = ['value' => TransferService::plain($this->variations->findById($variationId)), 'error' => null];
                } catch (\Throwable $e) {
                    $outcome = ['value' => null, 'error' => TransferService::brief($e)];
                }
                return $outcome;
            }, $outcome);
        } catch (\Throwable $e) {
            $outer = TransferService::brief($e);
        }
        $outcome = self::settle($outcome, $outer);
        $data = is_array($outcome['value']) ? $outcome['value'] : [];
        return $this->variationCache[$variationId] = [
            'id' => $variationId,
            'itemId' => isset($data['itemId']) ? (int)$data['itemId'] : null,
            'number' => is_string($data['number'] ?? null) ? $data['number'] : '',
            'name' => is_string($data['name'] ?? null) ? $data['name'] : '',
            'storageCosts' => is_numeric($data['storageCosts'] ?? null) ? (float)$data['storageCosts'] : null,
            'purchasePrice' => is_numeric($data['purchasePrice'] ?? null) ? (float)$data['purchasePrice'] : null,
            'error' => $outcome['error'],
        ];
    }

    /**
     * @return array ['price' => float|null, 'error' => string|null]
     */
    public function salesPrice(int $salesPriceId, int $variationId): array
    {
        $key = $salesPriceId . '/' . $variationId;
        if (isset($this->priceCache[$key])) {
            return $this->priceCache[$key];
        }
        $outcome = null;
        $outer = null;
        try {
            $this->unguarded->run(function () use ($salesPriceId, $variationId, &$outcome) {
                try {
                    $outcome = ['value' => TransferService::plain($this->salesPrices->show($salesPriceId, $variationId)), 'error' => null];
                } catch (\Throwable $e) {
                    $outcome = ['value' => null, 'error' => TransferService::brief($e)];
                }
                return $outcome;
            }, $outcome);
        } catch (\Throwable $e) {
            $outer = TransferService::brief($e);
        }
        $outcome = self::settle($outcome, $outer);
        $data = is_array($outcome['value']) ? $outcome['value'] : [];
        $price = is_numeric($data['price'] ?? null) ? (float)$data['price'] : null;
        $error = $outcome['error'];
        if ($error === null && $price === null) {
            $error = 'no price in the answer';
        }
        return $this->priceCache[$key] = ['price' => $price, 'error' => $error];
    }

    /**
     * Run-day prices of several variations: the main sales price, the comparison prices and storageCosts (spec 5.3).
     *
     * @param int[] $variationIds
     * @param int[] $compareIds
     * @return array variationId => ['price' => float|null, 'error' => string|null, 'compare' => [id => float|null],
     *               'storageCosts' => float|null]
     */
    public function prices(array $variationIds, int $salesPriceId, array $compareIds): array
    {
        $prices = [];
        foreach (array_values(array_unique(array_map('intval', $variationIds))) as $variationId) {
            $main = $this->salesPrice($salesPriceId, $variationId);
            $compare = [];
            foreach ($compareIds as $compareId) {
                if ((int)$compareId !== $salesPriceId) {
                    $compare[(int)$compareId] = $this->salesPrice((int)$compareId, $variationId)['price'];
                }
            }
            $prices[$variationId] = $main + ['compare' => $compare, 'storageCosts' => $this->variation($variationId)['storageCosts']];
        }
        ksort($prices);
        return $prices;
    }

    /**
     * The closure's outcome if it ran (also when processUnguarded() threw afterwards), else an error.
     *
     * @param mixed $outcome
     * @param string|null $outer error of processUnguarded() itself
     */
    private static function settle($outcome, $outer): array
    {
        if (is_array($outcome) && array_key_exists('error', $outcome)) {
            return $outcome;
        }
        return ['value' => null, 'error' => $outer !== null ? $outer : 'processUnguarded did not run'];
    }
}
