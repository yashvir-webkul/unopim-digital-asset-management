<?php

use Webkul\Attribute\Models\Attribute;
use Webkul\DAM\Helpers\Exporters\Product\Exporter as DamProductExporter;
use Webkul\DAM\Helpers\Exporters\Product\MeasurementAwareExporter;
use Webkul\DAM\Helpers\Importers\Product\Importer as DamProductImporter;
use Webkul\DAM\Helpers\Importers\Product\MeasurementAwareImporter;
use Webkul\DAM\Models\Asset;
use Webkul\DataTransfer\Helpers\Exporters\Product\Exporter as CoreProductExporter;
use Webkul\DataTransfer\Helpers\Importers\Product\Importer as CoreProductImporter;
use Webkul\Product\Normalizer\ProductAttributeValuesNormalizer;

it('resolves the core product exporter and importer to the DAM overrides after boot', function () {
    $exporter = class_exists('Webkul\\Measurement\\Helpers\\Exporters\\ProductExporter')
        ? MeasurementAwareExporter::class
        : DamProductExporter::class;

    $importer = class_exists('Webkul\\Measurement\\Helpers\\Importers\\Product\\Importer')
        ? MeasurementAwareImporter::class
        : DamProductImporter::class;

    expect(app(CoreProductExporter::class))->toBeInstanceOf($exporter)
        ->and(app(CoreProductImporter::class))->toBeInstanceOf($importer);
});

it('keeps asset paths in selection order alongside core quick export columns', function (): void {
    $images = Attribute::factory()->create(['type' => 'asset']);
    $cover = Attribute::factory()->create(['type' => 'asset']);
    $gallery = Attribute::factory()->create(['type' => 'gallery']);
    $first = Asset::factory()->create(['path' => 'assets/Root/first.jpg']);
    $second = Asset::factory()->create(['path' => 'assets/Root/second.jpg']);

    $values = app(ProductAttributeValuesNormalizer::class)->normalizeAttributes([
        $images->code  => [$second->id, $first->id, $second->id],
        $gallery->code => ['front.jpg', 'back.jpg'],
        $cover->code   => (string) $first->id,
    ], ['forExport' => 'true', 'locale' => 'en_US']);

    expect($values)->toBe([
        $images->code  => 'assets/Root/second.jpg, assets/Root/first.jpg',
        $gallery->code => 'front.jpg, back.jpg',
        $cover->code   => 'assets/Root/first.jpg',
    ]);
});
