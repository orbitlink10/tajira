<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesStoreData;
use Tests\TestCase;

class EditorImageUploadTest extends TestCase
{
    use CreatesStoreData, RefreshDatabase;

    public function test_editor_upload_returns_a_stored_webp_url(): void
    {
        Storage::fake('public');
        $response = $this->actingAs($this->admin())->postJson(route('admin.media.store'), [
            'image' => UploadedFile::fake()->image('outdoor-access-point.png', 100, 100),
            'alt' => 'Outdoor access point',
        ])->assertOk();

        $medium = Media::query()->sole();
        Storage::disk('public')->assertExists($medium->path);
        $response->assertJsonPath('location', Storage::disk('public')->url($medium->path));
        $this->assertSame('image/webp', $medium->mime);
    }

    public function test_editor_upload_rejects_non_images_and_unauthorized_roles(): void
    {
        $this->actingAs($this->admin())->postJson(route('admin.media.store'), [
            'image' => UploadedFile::fake()->create('file.txt', 1, 'text/plain'),
            'alt' => 'Invalid file',
        ])->assertUnprocessable()->assertJsonValidationErrors('image');

        $this->actingAs($this->admin(User::ROLE_ORDER_MANAGER))->postJson(route('admin.media.store'), [
            'image' => UploadedFile::fake()->image('image.png'),
            'alt' => 'Image',
        ])->assertForbidden();
    }
}
