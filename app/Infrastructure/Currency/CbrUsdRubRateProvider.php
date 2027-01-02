<?php

declare(strict_types=1);

namespace App\Infrastructure\Currency;

use App\Application\Currency\DTO\UsdRubRate;
use App\Application\Currency\Ports\UsdRubRateProviderInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use SimpleXMLElement;
use Throwable;

/**
 * Курс USD/RUB с официального XML ЦБ РФ.
 *
 * Успешный ответ кэшируется на несколько часов. Последний успешный
 * курс хранится дольше: если ЦБ временно недоступен, интерфейс
 * показывает его с пометкой «устаревший», а не теряет рубли совсем.
 * Результат неудачной попытки тоже кэшируется на короткое время,
 * чтобы каждый рендер таблицы не ждал таймаут внешнего запроса.
 */
final class CbrUsdRubRateProvider implements UsdRubRateProviderInterface
{
    private const CACHE_KEY = 'currency.usd_rub.current';

    private const LAST_SUCCESS_CACHE_KEY = 'currency.usd_rub.last_success';

    private bool $resolved = false;

    private ?UsdRubRate $resolvedRate = null;

    public function current(): ?UsdRubRate
    {
        if ($this->resolved) {
            return $this->resolvedRate;
        }

        $this->resolved = true;

        return $this->resolvedRate = $this->resolve();
    }

    private function resolve(): ?UsdRubRate
    {
        $cached = Cache::get(self::CACHE_KEY);

        if ($cached instanceof UsdRubRate) {
            return $cached;
        }

        // Неудачная попытка уже была недавно закэширована.
        if ($cached === false) {
            return null;
        }

        $fresh = $this->fetch();

        if ($fresh !== null) {
            Cache::put(self::CACHE_KEY, $fresh, now()->addMinutes($this->minutes('cache_ttl_minutes', 360)));
            Cache::put(self::LAST_SUCCESS_CACHE_KEY, $fresh, now()->addDays(30));

            return $fresh;
        }

        $lastSuccess = Cache::get(self::LAST_SUCCESS_CACHE_KEY);

        if ($lastSuccess instanceof UsdRubRate) {
            $stale = $lastSuccess->asStale();
            Cache::put(self::CACHE_KEY, $stale, now()->addMinutes($this->minutes('retry_ttl_minutes', 5)));

            return $stale;
        }

        $fallback = (float) config('currency.usd_rub.fallback', 0);

        if ($fallback > 0) {
            $rate = new UsdRubRate(rate: $fallback, isFallback: true);
            Cache::put(self::CACHE_KEY, $rate, now()->addMinutes($this->minutes('retry_ttl_minutes', 5)));

            return $rate;
        }

        Cache::put(self::CACHE_KEY, false, now()->addMinutes($this->minutes('retry_ttl_minutes', 5)));

        return null;
    }

    private function fetch(): ?UsdRubRate
    {
        $url = (string) config('currency.usd_rub.url', '');

        if ($url === '') {
            return null;
        }

        $timeout = max(1, (int) config('currency.usd_rub.timeout', 5));

        try {
            $response = Http::timeout($timeout)
                ->connectTimeout(min($timeout, 5))
                ->withUserAgent((string) config('app.name', 'STEDAM').' admin')
                ->accept('application/xml,text/xml,*/*')
                ->get($url);
        } catch (Throwable $exception) {
            Log::warning('Не удалось получить курс USD/RUB с сайта ЦБ РФ', [
                'url' => $url,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('ЦБ РФ вернул ошибку при запросе курса USD/RUB', [
                'url' => $url,
                'status' => $response->status(),
            ]);

            return null;
        }

        return $this->parse($response->body());
    }

    private function parse(string $body): ?UsdRubRate
    {
        $xml = @simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);

        if ($xml === false) {
            Log::warning('Не удалось разобрать XML курсов ЦБ РФ');

            return null;
        }

        foreach ($xml->Valute as $valute) {
            if (strtoupper(trim((string) $valute->CharCode)) !== 'USD') {
                continue;
            }

            $nominal = (float) str_replace(',', '.', trim((string) $valute->Nominal));
            $value = (float) str_replace(',', '.', trim((string) $valute->Value));

            if ($nominal <= 0 || $value <= 0) {
                return null;
            }

            return new UsdRubRate(
                rate: $value / $nominal,
                officialDate: trim((string) $xml['Date']) ?: null,
            );
        }

        return null;
    }

    private function minutes(string $key, int $default): int
    {
        return max(1, (int) config('currency.usd_rub.'.$key, $default));
    }
}
