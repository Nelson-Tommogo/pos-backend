<?php

namespace Tests;

use App\Models\User;
use Database\Seeders\NTGlobalTechnologiesDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

final class ApiSecurityTest extends PostgresCase
{
    public function testDemoSeederIsIdempotentAndCreatesSampleShopRecords(): void
    {
        for ($run = 0; $run < 2; $run++) {
            $this->assertSame(0, Artisan::call('db:seed', [
                '--class' => NTGlobalTechnologiesDemoSeeder::class,
                '--force' => true,
            ]), Artisan::output());
        }

        $shopId = DB::table('shops')->where('name', 'NTGlobalTechnologies Demo Shop')->value('id');
        $this->assertNotNull($shopId);
        $this->assertSame(2, DB::table('users')->where('shop_id', $shopId)->count());
        $admin = User::where('email', 'admin@ntglobaltechnologies.test')->firstOrFail();
        $this->assertSame('platform_admin', $admin->role);
        $this->assertNull($admin->shop_id);
        $this->assertTrue(Hash::check('NTGlobalTechnologies-Demo-123!', $admin->password));
        $platformToken = $admin->createToken('test')->plainTextToken;
        $this->assertCount(1, $this->api(200, 'GET', 'shops', token: $platformToken)['data']);
        $this->api(422, 'GET', 'sales', token: $platformToken);
        $this->assertCount(4, $this->api(200, 'GET', "sales?shop_id=$shopId", token: $platformToken)['data']);
        $allAnalytics = $this->api(200, 'GET', 'analytics', token: $platformToken);
        $this->assertCount(1, $allAnalytics['shops']);
        $this->assertSame(4, $allAnalytics['shops'][0]['totals']['sale_count']);
        $shopAnalytics = $this->api(200, 'GET', "analytics?shop_id=$shopId", token: $platformToken);
        $this->assertSame(4, $shopAnalytics['shops'][0]['totals']['sale_count']);
        $this->assertCount(4, $this->api(200, 'GET', "payments?shop_id=$shopId", token: $platformToken)['data']);
        $this->assertCount(2, $this->api(200, 'GET', "purchases?shop_id=$shopId", token: $platformToken)['data']);
        $this->assertCount(4, $this->api(200, 'GET', "products?shop_id=$shopId", token: $platformToken)['data']);
        $this->assertCount(4, $this->api(200, 'GET', "inventory?shop_id=$shopId", token: $platformToken)['data']);
        $this->assertCount(11, $this->api(200, 'GET', "inventory/movements?shop_id=$shopId", token: $platformToken)['data']);
        $this->assertCount(3, $this->api(200, 'GET', "expenses?shop_id=$shopId", token: $platformToken)['data']);
        $this->assertCount(1, $this->api(200, 'GET', "registers?shop_id=$shopId", token: $platformToken)['data']);
        $this->api(200, 'GET', "billing/subscription?shop_id=$shopId", token: $platformToken);
        $this->api(422, 'GET', 'sales?shop_id=999999', token: $platformToken);

        $businessAdmin = User::where('email', 'shopadmin@ntglobaltechnologies.test')->firstOrFail();
        $this->assertSame('administrator', $businessAdmin->role);
        $this->assertSame($shopId, $businessAdmin->shop_id);
        $businessToken = $businessAdmin->createToken('test')->plainTextToken;
        $this->api(403, 'GET', 'shops', token: $businessToken);
        $this->assertCount(4, $this->api(200, 'GET', "sales?shop_id=999999", token: $businessToken)['data']);
        $this->api(200, 'PATCH', 'settings', ['name' => 'Updated demo shop'], $businessToken);
        $events = $this->api(200, 'GET', "audit-events?shop_id=$shopId", token: $platformToken);
        $this->assertSame('settings.update', $events['data'][0]['action']);
        $this->api(403, 'PATCH', "settings?shop_id=$shopId", ['name' => 'Platform write attempt'], $platformToken);
        $this->assertSame(1, DB::table('branches')->where('shop_id', $shopId)->count());
        $this->assertSame(1, DB::table('registers')->where('shop_id', $shopId)->count());
        $this->assertSame(4, DB::table('products')->where('shop_id', $shopId)->count());
        $this->assertSame(4, DB::table('inventory')->where('shop_id', $shopId)->count());
        $this->assertSame(11, DB::table('stock_movements')->where('shop_id', $shopId)->count());
        $this->assertSame(1, DB::table('suppliers')->where('shop_id', $shopId)->count());
        $this->assertSame(2, DB::table('customers')->where('shop_id', $shopId)->count());
        $this->assertSame(2, DB::table('purchases')->where('shop_id', $shopId)->count());
        $this->assertSame(1, DB::table('purchases')->where('shop_id', $shopId)->whereNotNull('received_at')->count());
        $this->assertSame(4, DB::table('sales')->where('shop_id', $shopId)->count());
        $this->assertSame(4, DB::table('payments')->where('shop_id', $shopId)->count());
        $this->assertSame(3, DB::table('expenses')->where('shop_id', $shopId)->count());
        $this->assertSame(18000, DB::table('customers')->where('shop_id', $shopId)->where('email', 'grace@example.test')->value('balance_minor'));
    }

    public function testPlatformAnalyticsGroupsCurrenciesAndAcceptsShopAndBranchFilters(): void
    {
        $platform = $this->platform();
        [$firstAdmin, $firstShopId] = $this->shop($platform, 'first');
        [$secondAdmin, $secondShopId] = $this->shop($platform, 'second');
        $this->api(200, 'PATCH', 'settings', ['currency' => 'USD'], $secondAdmin);
        $firstBranch = $this->branch($firstAdmin, 'First branch');
        $secondBranch = $this->branch($secondAdmin, 'Second branch');

        $all = $this->api(200, 'GET', 'analytics', token: $platform);
        $this->assertCount(2, $all['shops']);
        $this->assertSame(['KES', 'USD'], array_column($all['shops'], 'currency'));
        $this->assertSame([$firstShopId, $secondShopId], array_column($all['shops'], 'shop_id'));

        $selected = $this->api(200, 'GET', "analytics?shop_id=$secondShopId", token: $platform);
        $this->assertCount(1, $selected['shops']);
        $this->assertSame('USD', $selected['shops'][0]['currency']);

        $branchFiltered = $this->api(200, 'GET', "analytics?branch_id=$firstBranch", token: $platform);
        $this->assertCount(1, $branchFiltered['shops']);
        $this->assertSame($firstShopId, $branchFiltered['shops'][0]['shop_id']);
        $this->api(422, 'GET', "analytics?shop_id=$firstShopId&branch_id=$secondBranch", token: $platform);
        $this->api(422, 'GET', 'analytics?product_id=999999', token: $platform);
    }

    public function testTenantRoleAndBranchBoundaries(): void
    {
        $platform = $this->platform();
        [$admin, $shopId] = $this->shop($platform);
        [$other] = $this->shop($platform, 'other');
        $branch = $this->branch($admin);
        $second = $this->branch($admin, 'Second');
        [$cashier] = $this->cashier($admin, $branch);

        $this->api(401, 'GET', 'me');
        $this->api(422, 'GET', 'products', token: $platform);
        $this->assertSame([], $this->api(200, 'GET', "products?shop_id=$shopId", token: $platform)['data']);
        $this->api(403, 'POST', "products?shop_id=$shopId", [
            'name' => 'Platform write attempt', 'sku' => 'PLATFORM-1', 'price_minor' => 100, 'cost_minor' => 50,
        ], $platform);
        $this->api(403, 'GET', 'analytics', token: $cashier);
        $this->api(403, 'GET', 'audit-events', token: $cashier);
        $this->api(403, 'GET', "inventory/$second/1", token: $cashier);
        $this->api(404, 'GET', "branches/$branch", token: $other);
        $this->api(404, 'GET', 'receipts/'.str_repeat('9', 30), token: $admin);

        $payload = [
            'name' => 'Second admin', 'email' => 'second-admin@example.test', 'password' => self::PASSWORD,
            'role' => 'platform_admin', 'shop_id' => -1, 'branch_id' => $second,
        ];
        $this->api(403, 'POST', "shops/$shopId/administrators", $payload, $admin);
        $this->api(422, 'POST', 'users', $payload, $admin);
        $created = $this->api(201, 'POST', "shops/$shopId/administrators", $payload, $platform);
        $this->assertSame('administrator', $created['role']);
        $this->assertSame($shopId, $created['shop_id']);
        $this->assertNull($created['branch_id']);
        $this->assertArrayNotHasKey('password', $created);
        $query = 'audit-events?action=shop.administrator.create&subject_id='.$created['id'];
        $this->assertCount(1, $this->api(200, 'GET', $query, token: $admin)['data']);
        $this->assertSame([], $this->api(200, 'GET', $query, token: $other)['data']);
    }

    public function testRoleBasedReadAccessAndAssignedBranchScope(): void
    {
        $platform = $this->platform();
        [$admin, $shopId] = $this->shop($platform, 'rbac');
        $branch = $this->branch($admin, 'Assigned branch');
        $otherBranch = $this->branch($admin, 'Other branch');

        $createStaff = function (string $role, string $email) use ($admin, $branch): string {
            $user = $this->api(201, 'POST', 'users', [
                'name' => ucfirst($role),
                'email' => $email,
                'password' => self::PASSWORD,
                'role' => $role,
                'branch_id' => $branch,
            ], $admin);

            return $this->api(200, 'POST', 'auth/login', [
                'email' => $email,
                'password' => self::PASSWORD,
            ])['token'];
        };
        $cashier = $createStaff('cashier', 'rbac-cashier@example.test');
        $stockClerk = $createStaff('stock_clerk', 'rbac-stock@example.test');
        $accountant = $createStaff('accountant', 'rbac-accountant@example.test');
        $manager = $createStaff('branch_manager', 'rbac-manager@example.test');

        $this->api(200, 'GET', 'products', token: $cashier);
        $this->api(200, 'GET', 'customers', token: $cashier);
        $this->api(200, 'GET', 'inventory', token: $cashier);
        $this->api(403, 'GET', 'suppliers', token: $cashier);
        $this->api(403, 'GET', 'expenses', token: $cashier);
        $this->api(403, 'GET', 'settings', token: $cashier);
        $this->api(200, 'GET', 'receipt-settings', token: $cashier);
        $this->api(403, 'GET', 'analytics', token: $cashier);

        $this->api(200, 'GET', 'products', token: $stockClerk);
        $this->api(200, 'GET', 'suppliers', token: $stockClerk);
        $this->api(200, 'GET', 'inventory', token: $stockClerk);
        $this->api(200, 'GET', 'purchases', token: $stockClerk);
        $this->api(403, 'GET', 'customers', token: $stockClerk);
        $this->api(403, 'GET', 'sales', token: $stockClerk);
        $this->api(403, 'GET', 'expenses', token: $stockClerk);

        $this->api(200, 'GET', 'sales', token: $accountant);
        $this->api(200, 'GET', 'payments', token: $accountant);
        $this->api(200, 'GET', 'purchases', token: $accountant);
        $this->api(200, 'GET', 'expenses', token: $accountant);
        $this->api(200, 'GET', 'analytics', token: $accountant);
        $this->api(403, 'GET', 'products', token: $accountant);
        $this->api(403, 'GET', 'inventory', token: $accountant);
        $this->api(403, 'GET', 'suppliers', token: $accountant);

        $visibleBranches = $this->api(200, 'GET', 'branches', token: $manager)['data'];
        $this->assertSame([$branch], array_column($visibleBranches, 'id'));
        $this->api(200, 'GET', 'settings', token: $manager);
        $this->api(200, 'GET', 'analytics', token: $manager);
        $this->api(404, 'GET', "branches/$otherBranch", token: $manager);
        $this->api(403, 'GET', 'shops', token: $manager);

        $this->assertSame($shopId, DB::table('users')->where('email', 'rbac-manager@example.test')->value('shop_id'));
    }

    public function testResetLinksAreSingleUseAndRevokeAccessTokens(): void
    {
        [$token, , $email] = $this->shop($this->platform());
        $user = User::where('email', $email)->firstOrFail();
        $reset = Password::createToken($user);
        $newPassword = 'New-test-password-123!';
        $credentials = [
            'email' => $email, 'token' => $reset, 'password' => $newPassword, 'password_confirmation' => $newPassword,
        ];

        $this->api(200, 'POST', 'auth/reset-password', $credentials);
        $this->api(422, 'POST', 'auth/reset-password', $credentials);
        $this->api(401, 'GET', 'me', token: $token);
        $bad = $this->api(422, 'POST', 'auth/login', ['email' => $email, 'password' => self::PASSWORD]);
        $missing = $this->api(422, 'POST', 'auth/login', ['email' => 'unknown@example.test', 'password' => self::PASSWORD]);
        $this->assertSame($bad, $missing);
        $newToken = $this->api(200, 'POST', 'auth/login', ['email' => $email, 'password' => $newPassword])['token'];
        $this->api(200, 'POST', 'auth/logout', token: $newToken);
        $this->api(401, 'GET', 'me', token: $newToken);
    }

    public function testAuthThrottlingAndCorsOriginAllowlist(): void
    {
        [, , $email] = $this->shop($this->platform());
        $path = 'auth/login';
        $credentials = ['email' => $email, 'password' => 'incorrect-password'];
        for ($attempt = 0; $attempt < 9; $attempt++) {
            $this->api(422, 'POST', $path, $credentials);
        }
        $throttled = $this->request('POST', $path, $credentials);
        $this->assertSame(429, $throttled->getStatusCode());
        $this->assertTrue($throttled->headers->has('Retry-After'));

        $allowed = $this->request('OPTIONS', 'me', headers: [
            'HTTP_ORIGIN' => 'https://register.example.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
        $this->assertSame('https://register.example.test', $allowed->headers->get('Access-Control-Allow-Origin'));

        foreach ([
            'https://pos-preview.vercel.app',
            'https://ntglobaltechnologies.com',
            'https://pos.ntglobaltechnologies.com',
            'http://pos.ntglobaltechnologies.com',
            'http://pos-preview.vercel.app',
        ] as $origin) {
            $allowedPattern = $this->request('OPTIONS', 'me', headers: [
                'HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            ]);
            $this->assertSame($origin, $allowedPattern->headers->get('Access-Control-Allow-Origin'));
        }

        $denied = $this->request('OPTIONS', 'me', headers: [
            'HTTP_ORIGIN' => 'https://untrusted.example.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
        $this->assertFalse($denied->headers->has('Access-Control-Allow-Origin'));
    }

    public function testImportValidationRollsBackRecordsMailAndAudit(): void
    {
        [$admin] = $this->shop($this->platform());
        [$cashier] = $this->cashier($admin, $this->branch($admin));
        $before = DB::table('jobs')->count();
        $file = tempnam(sys_get_temp_dir(), 'pos_csv_');
        $this->assertIsString($file);
        try {
            file_put_contents($file, "name,email\nValid,valid@example.test\nInvalid,not-an-email\n");
            $upload = ['file' => new UploadedFile($file, 'customers.csv', 'text/csv', null, true)];
            $this->api(403, 'POST', 'customers/import', token: $cashier, files: $upload);
            $this->api(422, 'POST', 'customers/import', token: $admin, files: $upload);
            $this->assertSame(0, DB::table('customers')->count());
            $this->assertSame($before, DB::table('jobs')->count());
            $this->assertSame(0, DB::table('audit_events')->where('action', 'records.import')->count());

            file_put_contents($file, "name,email\nValid,valid@example.test\n");
            $this->api(201, 'POST', 'customers/import', token: $admin, files: $upload);
            $this->assertSame($before + 1, DB::table('jobs')->count());
        } finally {
            unlink($file);
        }
    }

    public function testAuditHistoryCannotBeAlteredThroughOrdinarySql(): void
    {
        [$admin] = $this->shop($this->platform());
        $this->branch($admin);
        $event = DB::table('audit_events')->where('action', 'record.create')->firstOrFail();
        $this->assertSame('branches', $event->subject_type);
        foreach (['UPDATE audit_events SET action = action', 'DELETE FROM audit_events', 'TRUNCATE audit_events'] as $statement) {
            try {
                DB::statement($statement);
                $this->fail('Audit history accepted a mutation.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Audit events are append-only', $exception->getMessage());
            }
        }
    }
}
