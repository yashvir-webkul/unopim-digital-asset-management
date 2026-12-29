<?php

namespace Webkul\DAM\Helpers\Normalizers;

use Webkul\Attribute\Services\AttributeService;
use Webkul\DAM\Repositories\AssetRepository;
use Webkul\DAM\Support\AssetIds;
use Webkul\Product\Normalizer\ProductAttributeValuesNormalizer;

class ProductValuesNormalizer extends ProductAttributeValuesNormalizer
{
    public function __construct(
        AttributeService $attributeService,
        protected AssetRepository $assetRepository
    ) {
        parent::__construct($attributeService);
    }

    public function normalizeAttributes(array $attributeValues, array $options = []): array
    {
        $attributes = $this->attributeService->findByCodes(array_keys($attributeValues)) ?? [];
        $idsByCode = [];
        $assetIds = [];

        foreach ($attributes as $code => $attribute) {
            if ($attribute->type !== 'asset') {
                continue;
            }

            $idsByCode[$code] = AssetIds::parse($attributeValues[$code]);
            $assetIds += array_flip($idsByCode[$code]);
        }

        $paths = [];

        foreach (array_chunk(array_keys($assetIds), 1000) as $ids) {
            $paths += $this->assetRepository->getModel()->newQuery()
                ->whereIn('id', $ids)
                ->pluck('path', 'id')
                ->all();
        }

        foreach ($idsByCode as $code => $ids) {
            $attributeValues[$code] = collect($ids)
                ->map(fn (int $id): ?string => $paths[$id] ?? null)
                ->filter()
                ->implode(', ');
        }

        return parent::normalizeAttributes($attributeValues, $options);
    }
}
