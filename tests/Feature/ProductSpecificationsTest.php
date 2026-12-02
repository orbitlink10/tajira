<?php

namespace Tests\Feature;

use App\Models\Attribute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\CreatesStoreData;
use Tests\TestCase;

class ProductSpecificationsTest extends TestCase
{
    use CreatesStoreData, RefreshDatabase;

    public function test_reviewed_import_is_previewable_and_preserves_existing_specs_prices_and_stock(): void
    {
        $empty = $this->product(['price_minor' => 123400, 'stock_quantity' => 7]);
        $existing = $this->product(['technical_specifications' => [['label' => 'Ports', 'value' => '16']]]);
        $path = tempnam(sys_get_temp_dir(), 'tajira-specs-');
        File::put($path, json_encode(array_map(fn ($product) => [
            'sku' => $product->sku, 'source' => 'https://manufacturer.example/model',
            'source_type' => 'manufacturer', 'rows' => [['label' => 'Ports', 'value' => '8']],
        ], [$empty, $existing])));

        try {
            $this->artisan('catalogue:import-specifications', ['file' => $path, '--dry-run' => true])->assertSuccessful();
            $this->assertNull($empty->fresh()->technical_specifications);
            $this->artisan('catalogue:import-specifications', ['file' => $path])->assertSuccessful();
            $this->assertSame('8', $empty->fresh()->technical_specifications[0]['value']);
            $this->assertSame('16', $existing->fresh()->technical_specifications[0]['value']);
            $this->assertSame(123400, $empty->fresh()->price_minor);
            $this->assertSame(7, $empty->fresh()->stock_quantity);
            $this->assertDatabaseHas('audit_logs', ['auditable_id' => $empty->id, 'event' => 'product.specifications.imported']);
        } finally {
            File::delete($path);
        }
    }

    public function test_researched_specifications_render_without_internal_sources(): void
    {
        $product = $this->product([
            'technical_specifications' => [
                ['label' => 'Ethernet ports', 'value' => '2 x Gigabit RJ45'],
                ['label' => 'Operating temperature', 'value' => '-10 to 70 °C'],
                ['label' => 'Power Source', 'value' => '12 V DC'],
                ['label' => 'Radio Resource Management', 'value' => '802.11k supported'],
                ['label' => 'Specification Source', 'value' => 'https://manufacturer.example/specifications'],
            ],
            'source_notes' => 'Internal manufacturer research notes',
        ]);

        $this->get(route('products.show', $product->slug))->assertOk()
            ->assertSee('2 x Gigabit RJ45')->assertSee('-10 to 70 °C')
            ->assertSee('Power Source')->assertSee('802.11k supported')
            ->assertDontSee('Internal manufacturer research notes')
            ->assertDontSee('manufacturer.example')
            ->assertDontSee('Structured specifications for this product are still being verified');
    }

    public function test_existing_attributes_take_precedence_and_edits_preserve_researched_specifications(): void
    {
        $product = $this->product(['technical_specifications' => [
            ['label' => 'Port count', 'value' => '8'],
            ['label' => 'Mounting', 'value' => 'Wall'],
        ]]);
        $attribute = Attribute::create(['name' => 'Port count', 'slug' => 'test-port-count', 'code' => 'TEST_PORT_COUNT', 'type' => 'number']);
        $product->attributeValues()->create(['attribute_id' => $attribute->id, 'value_number' => 16]);

        $this->assertSame([
            ['label' => 'Port count', 'value' => '16', 'unit' => null],
            ['label' => 'Mounting', 'value' => 'Wall', 'unit' => null],
        ], $product->fresh()->specificationRows());

        $this->actingAs($this->admin())->put(route('admin.products.update', $product), [
            'name' => $product->name, 'slug' => $product->slug, 'sku' => $product->sku,
            'product_type' => 'simple', 'status' => 'published', 'tax_mode' => 'default', 'price' => '1500',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertCount(2, $product->fresh()->technical_specifications);
    }
}
