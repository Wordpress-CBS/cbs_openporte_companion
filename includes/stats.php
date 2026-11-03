<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

final class CB_OpenPorte_Companion_Stats
{
    private const OPTION_KEY = 'cb_openporte_companion_stats';

    private const RETENTION_DAYS = 90;

    /** @return array{pass: int, fail: int, daily: array<string, array{pass: int, fail: int}>} */
    public static function defaults(): array
    {
        return [
            'pass' => 0,
            'fail' => 0,
            'daily' => [],
        ];
    }

    public static function init(): void
    {
        add_action('openporte_verify_result', [self::class, 'record'], 10, 1);
    }

    public static function record(bool $passed): void
    {
        $stats = self::get();
        $day = wp_date('Y-m-d');

        if (! isset($stats['daily'][$day])) {
            $stats['daily'][$day] = ['pass' => 0, 'fail' => 0];
        }

        if ($passed) {
            ++$stats['pass'];
            ++$stats['daily'][$day]['pass'];
        } else {
            ++$stats['fail'];
            ++$stats['daily'][$day]['fail'];
        }

        $stats['daily'] = self::trimDaily($stats['daily']);
        update_option(self::OPTION_KEY, $stats, false);
    }

    /** @return array{pass: int, fail: int, daily: array<string, array{pass: int, fail: int}>} */
    public static function get(): array
    {
        $stored = get_option(self::OPTION_KEY, self::defaults());

        if (! is_array($stored)) {
            return self::defaults();
        }

        return array_merge(self::defaults(), $stored);
    }

    public static function reset(): void
    {
        delete_option(self::OPTION_KEY);
    }

    /**
     * @param array<string, array{pass?: int, fail?: int}> $daily
     *
     * @return array<string, array{pass: int, fail: int}>
     */
    private static function trimDaily(array $daily): array
    {
        ksort($daily);
        $cutoff = wp_date('Y-m-d', strtotime('-' . self::RETENTION_DAYS . ' days', current_time('timestamp')));

        foreach (array_keys($daily) as $date) {
            if ($date < $cutoff) {
                unset($daily[$date]);
            }
        }

        foreach ($daily as $date => $counts) {
            $daily[$date] = [
                'pass' => isset($counts['pass']) ? (int) $counts['pass'] : 0,
                'fail' => isset($counts['fail']) ? (int) $counts['fail'] : 0,
            ];
        }

        return $daily;
    }

    /**
     * Last N calendar days including today, oldest first.
     *
     * @return list<array{date: string, label: string, pass: int, fail: int, total: int}>
     */
    public static function chartSeries(int $days = 14): array
    {
        $stats = self::get();
        $series = [];
        $timestamp = current_time('timestamp');

        for ($i = $days - 1; $i >= 0; --$i) {
            $date = wp_date('Y-m-d', strtotime("-{$i} days", $timestamp));
            $pass = $stats['daily'][$date]['pass'] ?? 0;
            $fail = $stats['daily'][$date]['fail'] ?? 0;
            $series[] = [
                'date' => $date,
                'label' => wp_date('j M', strtotime($date)),
                'pass' => $pass,
                'fail' => $fail,
                'total' => $pass + $fail,
            ];
        }

        return $series;
    }
}
