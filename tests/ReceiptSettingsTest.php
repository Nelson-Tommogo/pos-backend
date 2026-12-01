<?php

namespace Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class ReceiptSettingsTest extends PostgresCase
{
    public function testReceiptDesignAndLogoCanBeManagedThroughDedicatedEndpoints(): void
    {
        Storage::fake('public');
        $platform = $this->platform();
        [$admin] = $this->shop($platform, 'receipt-settings');
        [$cashier] = $this->cashier($admin, $this->branch($admin));

        $design = [
            'header' => ['title' => 'Welcome', 'lines' => ['Local goods']],
            'sections' => [['type' => 'text', 'text' => 'Thank you!']],
            'style' => ['accent' => '#336699'],
        ];
        $saved = $this->api(200, 'PATCH', 'receipt-settings', $design, $admin);
        $this->assertSame($design, $saved);
        $this->assertSame($design, $this->api(200, 'GET', 'receipt-settings', token: $admin));
        $this->api(403, 'PATCH', 'receipt-settings', ['footer' => 'Not allowed'], $cashier);
        $this->api(422, 'PATCH', 'receipt-settings', ['logo_path' => 'untrusted/path.png'], $admin);
        $this->api(422, 'PATCH', 'receipt-settings', ['overflow' => str_repeat('x', 17000)], $admin);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=');
        $uploaded = $this->api(200, 'POST', 'receipt-settings/logo', files: [
            'image' => UploadedFile::fake()->createWithContent('logo.png', $png),
        ], token: $admin);
        $this->assertStringContainsString('/storage/shops/', $uploaded['logo_url']);
        $this->assertSame($design['header'], $uploaded['header']);
        $shopId = DB::table('users')->where('email', 'receipt-settings@example.test')->value('shop_id');
        $logoDirectory = "shops/$shopId/receipt";
        $this->assertCount(1, Storage::disk('public')->allFiles($logoDirectory));
        $this->assertSame($uploaded['logo_url'], $this->api(200, 'GET', 'settings', token: $admin)['receipt']['logo_url']);

        $this->api(422, 'POST', 'receipt-settings/logo', files: [
            'image' => UploadedFile::fake()->createWithContent('not-image.txt', 'not an image'),
        ], token: $admin);
        $replaced = $this->api(200, 'POST', 'receipt-settings/logo', files: [
            'image' => UploadedFile::fake()->createWithContent('replacement.png', $png),
        ], token: $admin);
        $this->assertNotSame($uploaded['logo_url'], $replaced['logo_url']);
        $this->assertCount(1, Storage::disk('public')->allFiles($logoDirectory));

        $deleted = $this->api(200, 'DELETE', 'receipt-settings/logo', token: $admin);
        $this->assertArrayNotHasKey('logo_url', $deleted);
        $this->assertSame($design, $deleted);
        $this->assertSame([], Storage::disk('public')->allFiles($logoDirectory));
        $this->assertSame(1, DB::table('audit_events')->where('action', 'receipt.settings.update')->count());
        $this->assertSame(2, DB::table('audit_events')->where('action', 'receipt.logo.upload')->count());
        $this->assertSame(1, DB::table('audit_events')->where('action', 'receipt.logo.delete')->count());
    }
}
