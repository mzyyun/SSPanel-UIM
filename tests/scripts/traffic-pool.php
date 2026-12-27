<?php

declare(strict_types=1);

use App\Services\DB;
use App\Services\TrafficPool;

require $argv[1] ?? 'vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        require_once 'src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    }
});
require_once 'src/Services/TrafficPool.php';

function verifyPool(bool $ok, string $detail): void
{
    if (! $ok) {
        throw new RuntimeException($detail);
    }
}

date_default_timezone_set('Asia/Shanghai');
$db = new DB();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'test_']);
$db->setAsGlobal();
$db->bootEloquent();
DB::statement('CREATE TABLE test_user (id INTEGER PRIMARY KEY, class INTEGER, account_standing TEXT,
    class_expire TEXT, node_group INTEGER, node_speedlimit INTEGER, node_iplimit INTEGER, u INTEGER, d INTEGER, transfer_enable INTEGER)');
DB::statement('CREATE TABLE test_node (node_bandwidth INTEGER)');
(require 'db/migrations/2026122702_create_traffic_pool.php')->up();
DB::table('node')->insert(['node_bandwidth' => 99]);
$member = ['class' => 1, 'class_expire' => '2031-01-01 00:00:00', 'account_standing' => 'active',
    'u' => 3, 'd' => 4, 'transfer_enable' => 5];
foreach ([$member, $member, ['class' => 0] + $member, ['account_standing' => 'banned_manual'] + $member,
    ['class_expire' => '2028-02-12 08:00:00'] + $member] as $row) {
    DB::table('user')->insert($row);
}
$at = strtotime('2028-02-12 00:00:00 UTC');
$first = static fn () => DB::table('user')->find(1);
TrafficPool::run($at - 1);
verifyPool($first()->u === 3 && DB::table('node')->value('node_bandwidth') === 99, 'bootstrap');
TrafficPool::run($at);
verifyPool($first()->transfer_enable === 522500000000000 && $first()->u === 0 && $first()->d === 0, 'equal split');
verifyPool(DB::table('node')->value('node_bandwidth') === 0 && DB::table('user')->find(3)->u === 3, 'node/free');
DB::table('user')->where('id', 1)->update(['u' => 500000000000000, 'class_expire' => '2032-01-01']);
DB::table('node')->update(['node_bandwidth' => 77]);
TrafficPool::run($at + 60);
verifyPool($first()->u === 500000000000000 && DB::table('node')->value('node_bandwidth') === 77, 'idempotence');
$half = $at + 29 * 43200;
DB::table('user')->insert(['u' => 0, 'd' => 0] + $member);
TrafficPool::run($half);
verifyPool($first()->transfer_enable === $first()->u && DB::table('user')->find(6)->transfer_enable === 181666666666666, 'weighted');
DB::table('user')->where('id', 1)->update(['class' => 0]);
TrafficPool::run($half + 60);
verifyPool(DB::table('user')->find(2)->transfer_enable === 363333333333333, 'departed usage');
TrafficPool::run($at + 29 * 86400 + 900);
verifyPool(DB::table('user')->find(2)->transfer_enable === 522500000000000, 'leap month catch-up');
verifyPool(TrafficPool::window(strtotime('2029-01-01 UTC'))[0] === strtotime('2028-12-12 UTC'), 'year rollover');

$plan = new App\Models\Product(['type' => 'tabp', 'content' => '{"time":365,"class_time":365,"class":1}']);
verifyPool($plan->isPoolPlan(), 'annual plan');
$plan->content = '{"time":30,"class_time":30,"class":1}';
verifyPool(! $plan->isPoolPlan(), 'monthly plan rejected');
DB::table('traffic_grants')->delete();
DB::table('traffic_pool')->update(['cycle' => 0]);
DB::table('user')->update(['class_expire' => date('Y-m-d H:i:s', time() + 86400)]);
TrafficPool::run();
$node = new App\Models\Node(['node_group' => 0, 'node_class' => 1]);
verifyPool(App\Services\Node\NodeService::usersOf($node)->count() === 3, 'eligible members only');
$buyer = App\Models\User::query()->find(2);
$buyer->u = 123;
$buyer->save();
$expires = $buyer->class_expire;
$quota = $buyer->transfer_enable;
$annual = App\Services\Purchase\Content::read('{"time":365,"class_time":365,"class":1,"bandwidth":1}');
App\Services\Entitlement::applyPlan($buyer, $annual, true);
TrafficPool::run();
$buyer->refresh();
verifyPool($buyer->u === 123 && $buyer->transfer_enable === $quota
    && strtotime($buyer->class_expire) === strtotime('+365 days', strtotime($expires)), 'renewal');
DB::table('user')->update(['class' => 0]);
TrafficPool::run();
verifyPool(DB::table('traffic_pool')->value('members') === 0, 'empty pool');
echo "Traffic pool checks passed.\n";
