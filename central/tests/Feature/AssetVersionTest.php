<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Asset URLs carry a version, so browsers holding a 7-day cached copy fetch the new file after an upgrade. */
class AssetVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_stylesheets_and_scripts_are_versioned_by_file_time(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();
        $mtime = filemtime(public_path('assets/app.css'));

        $this->assertStringContainsString('/assets/app.css?v='.$mtime, $html);
        $this->assertMatchesRegularExpression('#/assets/auth\.css\?v=\d+#', $html);
        $this->assertMatchesRegularExpression('#/assets/auth\.js\?v=\d+#', $html);
        $this->assertDoesNotMatchRegularExpression('#/assets/[a-z.-]+\.(css|js)"#', $html, 'no unversioned asset URL');
    }
}
