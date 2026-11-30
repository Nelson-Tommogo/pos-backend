<?php

namespace Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;

final class InventoryNotificationsAndImagesTest extends PostgresCase
{
    public function testLowStockAlertsOnlyGoToInventoryAuthorizedUsersOnThresholdCrossings(): void
    {
        [$admin] = $this->shop($this->platform(), 'inventory-alerts');
        $branch = $this->branch($admin);
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Coffee', 'sku' => 'COFFEE-ALERT', 'price_minor' => 1000, 'cost_minor' => 500,
        ], $admin)['id'];
        $this->api(201, 'POST', 'users', [
            'name' => 'Stock clerk', 'email' => 'stock-clerk@example.test', 'password' => self::PASSWORD,
            'role' => 'stock_clerk', 'branch_id' => $branch,
        ], $admin);
        $this->api(201, 'POST', 'users', [
            'name' => 'Accountant', 'email' => 'accountant@example.test', 'password' => self::PASSWORD,
            'role' => 'accountant', 'branch_id' => $branch,
        ], $admin);
        Artisan::call('queue:work', [
            'connection' => 'database', '--queue' => 'mail', '--stop-when-empty' => true, '--sleep' => 0,
        ]);

        $this->api(200, 'PUT', "inventory/$branch/$product", ['reorder_level' => 2], $admin);
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => 5, 'note' => 'Opening stock',
        ], $admin);
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => -3, 'note' => 'Sale',
        ], $admin);
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => -1, 'note' => 'Sale',
        ], $admin);
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => 3, 'note' => 'Restock',
        ], $admin);
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => -2, 'note' => 'Sale',
        ], $admin);
        $this->assertSame(4, DB::table('jobs')->where('queue', 'mail')->count());

        Artisan::call('queue:work', [
            'connection' => 'database', '--queue' => 'mail', '--stop-when-empty' => true, '--sleep' => 0,
        ]);
        $alerts = Mail::mailer()->getSymfonyTransport()->messages()
            ->filter(fn ($message) => str_starts_with($message->getOriginalMessage()->getSubject(), 'Low stock:'));
        $this->assertCount(4, $alerts);
        $recipients = $alerts->map(fn ($message) => $message->getEnvelope()->getRecipients()[0]->getAddress())->unique()->sort()->values()->all();
        $this->assertSame(['inventory-alerts@example.test', 'stock-clerk@example.test'], $recipients);
    }

    public function testProductImagesAreValidatedStoredAndRemovedWithinTheShop(): void
    {
        Storage::fake('public');
        $platform = $this->platform();
        [$admin] = $this->shop($platform, 'product-images');
        $branch = $this->branch($admin);
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Tea', 'sku' => 'TEA-IMAGE', 'price_minor' => 1000, 'cost_minor' => 500,
        ], $admin)['id'];
        [$otherAdmin] = $this->shop($platform, 'other-image-shop');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=');
        $file = UploadedFile::fake()->createWithContent('tea.png', $png);

        $uploaded = $this->api(200, 'POST', "products/$product/image", files: ['image' => $file], token: $admin);
        $this->assertStringContainsString('/storage/products/', $uploaded['image_url']);
        $this->assertArrayNotHasKey('image_path', $uploaded);
        $imagePath = 'products/'.DB::table('users')->where('email', 'product-images@example.test')->value('shop_id')."/$product/";
        $this->assertCount(1, Storage::disk('public')->allFiles($imagePath));
        $this->assertSame($uploaded['image_url'], $this->api(200, 'GET', "products/$product", token: $admin)['image_url']);
        $this->api(404, 'POST', "products/$product/image", files: [
            'image' => UploadedFile::fake()->createWithContent('foreign.png', $png),
        ], token: $otherAdmin);
        $this->api(422, 'POST', "products/$product/image", files: [
            'image' => UploadedFile::fake()->createWithContent('not-an-image.txt', 'not an image'),
        ], token: $admin);

        $secondUpload = $this->api(200, 'POST', "products/$product/image", files: [
            'image' => UploadedFile::fake()->createWithContent('replacement.png', $png),
        ], token: $admin);
        $this->assertNotSame($uploaded['image_url'], $secondUpload['image_url']);
        $this->assertCount(1, Storage::disk('public')->allFiles($imagePath));

        $deleted = $this->api(200, 'DELETE', "products/$product/image", token: $admin);
        $this->assertNull($deleted['image_url']);
        $this->assertSame([], Storage::disk('public')->allFiles($imagePath));
    }

    public function testDailyReportsAreDeduplicatedAndContainOnlyRoleAuthorizedSections(): void
    {
        [$admin] = $this->shop($this->platform(), 'daily-reports');
        $branch = $this->branch($admin);
        $secondBranch = $this->branch($admin, 'Second');
        $product = $this->api(201, 'POST', 'products', [
            'name' => 'Milk', 'sku' => 'MILK-DAILY', 'price_minor' => 1000, 'cost_minor' => 500,
        ], $admin)['id'];
        $this->api(201, 'POST', 'users', [
            'name' => 'Stock clerk', 'email' => 'daily-stock@example.test', 'password' => self::PASSWORD,
            'role' => 'stock_clerk', 'branch_id' => $branch,
        ], $admin);
        $this->api(201, 'POST', 'users', [
            'name' => 'Accountant', 'email' => 'daily-accountant@example.test', 'password' => self::PASSWORD,
            'role' => 'accountant', 'branch_id' => $branch,
        ], $admin);
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $branch, 'product_id' => $product, 'delta' => 4, 'note' => 'Opening stock',
        ], $admin);
        $this->api(200, 'POST', 'inventory/adjustments', [
            'branch_id' => $secondBranch, 'product_id' => $product, 'delta' => 3, 'note' => 'Opening stock',
        ], $admin);
        Artisan::call('queue:work', [
            'connection' => 'database', '--queue' => 'mail', '--stop-when-empty' => true, '--sleep' => 0,
        ]);

        Artisan::call('pos:send-daily-report');
        Artisan::call('pos:send-daily-report');
        $this->assertSame(3, DB::table('daily_report_deliveries')->count());
        $this->assertSame(3, DB::table('jobs')->where('queue', 'mail')->count());
        Artisan::call('queue:work', [
            'connection' => 'database', '--queue' => 'mail', '--stop-when-empty' => true, '--sleep' => 0,
        ]);

        $messages = Mail::mailer()->getSymfonyTransport()->messages()
            ->filter(fn ($message) => str_starts_with($message->getOriginalMessage()->getSubject(), 'Daily POS report:'))
            ->keyBy(fn ($message) => $message->getEnvelope()->getRecipients()[0]->getAddress());
        $this->assertCount(3, $messages);
        $this->assertStringContainsString('Current stock: 7 units', $messages['daily-reports@example.test']->getOriginalMessage()->getTextBody());
        $this->assertStringContainsString('Sales:', $messages['daily-reports@example.test']->getOriginalMessage()->getTextBody());
        $this->assertStringContainsString('Purchases:', $messages['daily-reports@example.test']->getOriginalMessage()->getTextBody());
        $this->assertStringContainsString('Current stock: 4 units', $messages['daily-stock@example.test']->getOriginalMessage()->getTextBody());
        $this->assertStringContainsString('Purchases:', $messages['daily-stock@example.test']->getOriginalMessage()->getTextBody());
        $this->assertStringNotContainsString('Sales:', $messages['daily-stock@example.test']->getOriginalMessage()->getTextBody());
        $this->assertStringContainsString('Sales:', $messages['daily-accountant@example.test']->getOriginalMessage()->getTextBody());
        $this->assertStringNotContainsString('Current stock:', $messages['daily-accountant@example.test']->getOriginalMessage()->getTextBody());
    }
}
