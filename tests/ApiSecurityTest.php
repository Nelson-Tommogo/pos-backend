<?php

namespace Tests;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

final class ApiSecurityTest extends PostgresCase
{
    public function testDatabaseSeederDoesNotCreateDemoRecords(): void
    {
        $this->assertSame(0, Artisan::call('db:seed', ['--force' => true]), Artisan::output());
        $this->assertSame(0, DB::table('shops')->count());
        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('products')->count());
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function testPlatformAdminReadsShopScopedResourcesForExplicitlySelectedShop(): void
    {
        $platform = $this->platform();
        [$firstAdmin, $firstShopId] = $this->shop($platform, 'platform-first');
        [$secondAdmin, $secondShopId] = $this->shop($platform, 'platform-second');
        $this->assertMatchesRegularExpression('/\A[a-z0-9]{20}\z/', $firstShopId);
        $this->assertMatchesRegularExpression('/\A[a-z0-9]{20}\z/', $secondShopId);
        $firstBranch = $this->branch($firstAdmin, 'First branch');
        $secondBranch = $this->branch($secondAdmin, 'Second branch');
        $firstCustomer = $this->api(201, 'POST', 'customers', ['name' => 'First shop customer'], $firstAdmin);
        $secondCustomer = $this->api(201, 'POST', 'customers', ['name' => 'Second shop customer'], $secondAdmin);

        foreach ([
            'branches',
            'customers',
            'products',
            'inventory',
            'inventory/movements',
            'sales',
            'settings',
            'receipt-settings',
            'gift-cards',
        ] as $endpoint) {
            $this->api(200, 'GET', "$endpoint?shop_id=$firstShopId", token: $platform);
            $this->api(200, 'GET', "$endpoint?shop_id=$secondShopId", token: $platform);
        }

        $firstBranches = $this->api(200, 'GET', "branches?shop_id=$firstShopId", token: $platform);
        $this->assertSame([$firstBranch], array_column($firstBranches['data'], 'id'));
        $secondBranches = $this->api(200, 'GET', "branches?shop_id=$secondShopId", token: $platform);
        $this->assertSame([$secondBranch], array_column($secondBranches['data'], 'id'));
        $firstCustomers = $this->api(200, 'GET', "customers?shop_id=$firstShopId", token: $platform);
        $this->assertSame([$firstCustomer['id']], array_column($firstCustomers['data'], 'id'));
        $secondCustomers = $this->api(200, 'GET', "customers?shop_id=$secondShopId", token: $platform);
        $this->assertSame([$secondCustomer['id']], array_column($secondCustomers['data'], 'id'));

        $allBranches = $this->api(200, 'GET', 'branches', token: $platform);
        $this->assertCount(2, $allBranches['data']);
        $this->assertSameCanonicalizing([$firstShopId, $secondShopId], array_column($allBranches['data'], 'shop_id'));
        foreach ([
            'inventory', 'inventory/movements', 'sales', 'settings', 'receipt-settings', 'products', 'gift-cards',
        ] as $endpoint) {
            $this->api(200, 'GET', $endpoint, token: $platform);
        }
        $this->assertCount(2, $this->api(200, 'GET', 'customers', token: $platform)['data']);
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
        $this->api(404, 'GET', 'analytics?product_id=999999', token: $platform);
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
        $this->assertSame([], $this->api(200, 'GET', "products?shop_id=$shopId", token: $platform)['data']);
        $this->assertSame([], $this->api(200, 'GET', 'products', token: $platform)['data']);
        $createdProduct = $this->api(201, 'POST', "products?shop_id=$shopId", [
            'name' => 'Platform write attempt', 'sku' => 'PLATFORM-1', 'price_minor' => 100, 'cost_minor' => 50,
        ], $platform);
        $this->assertSame($shopId, $createdProduct['shop_id']);
        $this->assertMatchesRegularExpression('/\A[a-z0-9]{20}\z/', $createdProduct['id']);
        $otherProduct = $this->api(201, 'POST', 'products', [
            'name' => 'Other shop product', 'sku' => 'OTHER-1', 'price_minor' => 100, 'cost_minor' => 50,
        ], $this->shop($platform, 'product-other')[0]);
        $this->api(403, 'GET', 'analytics', token: $cashier);
        $this->api(403, 'GET', 'audit-events', token: $cashier);
        $this->api(403, 'GET', "inventory/$second/{$otherProduct['id']}", token: $cashier);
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

    public function testNewLoginRevokesThePreviousDeviceSession(): void
    {
        [, , $email] = $this->shop($this->platform(), 'single-session');
        $firstToken = $this->api(200, 'POST', 'auth/login', [
            'email' => $email, 'password' => self::PASSWORD,
        ])['token'];
        $this->api(200, 'GET', 'me', token: $firstToken);

        $secondToken = $this->api(200, 'POST', 'auth/login', [
            'email' => $email, 'password' => self::PASSWORD,
        ])['token'];

        $this->api(401, 'GET', 'me', token: $firstToken);
        $this->assertSame($email, $this->api(200, 'GET', 'me', token: $secondToken)['email']);
        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id',
            User::where('email', $email)->value('id'))->count());
    }

    public function testInactiveBearerTokenIsDeletedAfterOneHour(): void
    {
        [, , $email] = $this->shop($this->platform(), 'idle-session');
        $token = $this->api(200, 'POST', 'auth/login', [
            'email' => $email, 'password' => self::PASSWORD,
        ])['token'];
        DB::table('personal_access_tokens')
            ->where('token', hash('sha256', $token))
            ->update(['last_used_at' => now()->subMinutes(61)]);

        $this->api(401, 'GET', 'me', token: $token);
        $this->assertSame(0, DB::table('personal_access_tokens')
            ->where('token', hash('sha256', $token))->count());
    }

    public function testPasswordlessAccountCreationQueuesPasswordSetupEmails(): void
    {
        $platform = $this->platform();
        $before = DB::table('jobs')->where('queue', 'mail')->count();
        $onboarded = $this->api(201, 'POST', 'shops', [
            'shop_name' => 'Passwordless onboarding',
            'name' => 'Shop Administrator',
            'email' => 'onboarded-admin@example.test',
        ], $platform);
        $this->assertArrayNotHasKey('password', $onboarded['administrator']);

        [$admin] = $this->shop($platform, 'passwordless-staff');
        $branch = $this->branch($admin);
        $created = $this->api(201, 'POST', 'users', [
            'name' => 'New Cashier',
            'email' => 'new-cashier@example.test',
            'password' => '',
            'role' => 'cashier',
            'branch_id' => $branch,
        ], $admin);
        $this->assertArrayNotHasKey('password', $created);
        $this->assertSame($before + 3, DB::table('jobs')->where('queue', 'mail')->count());

        $user = User::where('email', 'new-cashier@example.test')->firstOrFail();
        $this->assertNotSame('', $user->password);
        $this->assertNotSame(self::PASSWORD, $user->password);

        $this->assertSame(0, Artisan::call('queue:work', [
            'connection' => 'database', '--queue' => 'mail', '--stop-when-empty' => true, '--sleep' => 0,
        ]));
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $setupEmails = Mail::mailer()->getSymfonyTransport()->messages()
            ->filter(fn ($message) => str_starts_with($message->getOriginalMessage()->getSubject(), 'Set up your NTGlobalTechnologies POS account'));
        $recipients = $setupEmails
            ->flatMap(fn ($message) => $message->getEnvelope()->getRecipients())
            ->map(fn ($recipient) => $recipient->getAddress())
            ->sort()
            ->values()
            ->all();
        $this->assertSameCanonicalizing([
            'onboarded-admin@example.test',
            'passwordless-staff@example.test',
            'new-cashier@example.test',
        ], $recipients);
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
