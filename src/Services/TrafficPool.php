<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;

final class TrafficPool
{
    public const TOTAL = 1_100_000_000_000_000;
    public const BUDGET = self::TOTAL * 95 / 100;

    /** @return array{int, int} UTC half-open interval */
    public static function window(int $now): array
    {
        $utc = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('UTC'));
        $start = $utc->modify('first day of this month')->setTime(0, 0)->modify('+11 days');
        if ($utc < $start) {
            $start = $start->modify('-1 month');
        }

        return [$start->getTimestamp(), $start->modify('+1 month')->getTimestamp()];
    }

    public static function run(?int $timestamp = null): void
    {
        DB::connection()->transaction(static function () use ($timestamp): void {
            $pool = DB::table('traffic_pool')->where('id', 1)->lockForUpdate()->firstOrFail();
            $now = $timestamp ?? time();
            [$cycle, $next] = self::window($now);
            if ($cycle < $pool->cycle) {
                return;
            }

            $new = $cycle > $pool->cycle;
            $users = DB::table('user')->where('class', '>', 0)
                ->where('account_standing', 'active')
                ->where('class_expire', '>', date('Y-m-d H:i:s', $now))
                ->orderBy('id')->lockForUpdate()->get(['id', 'u', 'd', 'transfer_enable']);
            $grants = DB::table('traffic_grants')->where('cycle', $cycle)->get()->keyBy('user_id');
            $ids = $users->pluck('id')->all();
            $active = $grants->where('active', 1)->keys()->all();
            if (! $new && ! array_diff($ids, $active) && ! array_diff($active, $ids)) {
                foreach ($users as $user) {
                    $limit = $grants->get($user->id)->bytes;
                    if ($user->transfer_enable != $limit) {
                        DB::table('user')->where('id', $user->id)->update(['transfer_enable' => $limit]);
                    }
                }
                return;
            }

            $reset = $new && ($pool->cycle > 0 || $now === $cycle);
            if ($reset) {
                DB::table('node')->update(['node_bandwidth' => 0]);
                DB::table('user')->where('class', '>', 0)->update(['u' => 0, 'd' => 0, 'transfer_enable' => 0]);
                DB::table('user')->where('class', 0)->whereIn('id', DB::table('traffic_grants')
                    ->where('cycle', $pool->cycle)->select('user_id'))->update(['u' => 0, 'd' => 0]);
            }

            // Retain the usage of departed accounts, including deleted users.
            $budget = self::BUDGET;
            foreach ($grants->except($ids) as $id => $grant) {
                $spent = $grant->bytes;
                if ($grant->active) {
                    $row = DB::table('user')->where('id', $id)->lockForUpdate()->first();
                    if ($row !== null) {
                        $spent = $row->u + $row->d;
                        DB::table('user')->where('id', $id)->update(['transfer_enable' => 0]);
                    }
                    DB::table('traffic_grants')->where(['cycle' => $cycle, 'user_id' => $id])
                        ->update(['active' => 0, 'bytes' => $spent]);
                }
                $budget -= $spent;
            }

            $weights = $used = $starts = [];
            foreach ($users as $user) {
                $id = $user->id;
                $prior = $grants->get($id);
                $starts[$id] = $prior->granted_at ?? ($new || $grants->isEmpty() ? $cycle : $now);
                $weights[$id] = $next - $starts[$id];
                $used[$id] = $reset ? 0 : max($user->u + $user->d, $prior && ! $prior->active ? $prior->bytes : 0);
            }
            $limits = self::allocate($budget, $weights, $used);
            foreach ($users as $user) {
                $id = $user->id;
                $values = ['transfer_enable' => $limits[$id]];
                if (! $reset && $used[$id] > $user->u + $user->d) {
                    $values['d'] = $used[$id] - $user->u;
                }
                DB::table('user')->where('id', $id)->update($values);
                DB::table('traffic_grants')->updateOrInsert(['cycle' => $cycle, 'user_id' => $id],
                    ['bytes' => $limits[$id], 'granted_at' => $starts[$id], 'active' => 1]);
            }
            DB::table('traffic_pool')->where('id', 1)->update([
                'cycle' => $cycle, 'members' => count($ids),
            ]);
        }, 3);
    }

    /**
     * Allocate by time in the cycle, freezing accounts already above their new share.
     * @param array<int,int> $weights
     * @param array<int,int> $used
     * @return array<int,int>
     */
    public static function allocate(int $budget, array $weights, array $used): array
    {
        $limits = [];
        while ($weights !== []) {
            $total = array_sum($weights);
            $frozen = false;
            foreach ($weights as $id => $weight) {
                $limit = (int) bcdiv(bcmul((string) max(0, $budget), (string) $weight, 0), (string) $total, 0);
                if ($used[$id] > $limit) {
                    $limits[$id] = $used[$id];
                    $budget -= $used[$id];
                    unset($weights[$id]);
                    $frozen = true;
                    break;
                }
                $limits[$id] = $limit;
            }
            if (! $frozen) {
                break;
            }
        }

        return $limits;
    }
}
