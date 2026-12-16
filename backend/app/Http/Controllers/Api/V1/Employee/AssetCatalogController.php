<?php

namespace App\Http\Controllers\Api\V1\Employee;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\AssetCatalogItem;
use App\Models\EmployeeAsset;
use App\Services\CloudinaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AssetCatalogController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAccess($request, 'view');

        $items = AssetCatalogItem::query()
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->string('category')->toString()))
            ->when($request->has('is_active') && $request->input('is_active') !== '', fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = $request->string('search')->toString();
                $q->where(function ($sq) use ($term): void {
                    $sq->where('name', 'like', "%{$term}%")
                        ->orWhere('asset_code', 'like', "%{$term}%")
                        ->orWhere('serial_number', 'like', "%{$term}%")
                        ->orWhere('brand_model', 'like', "%{$term}%");
                });
            })
            ->orderBy('name')
            ->paginate($request->integer('per_page', 50));

        return $this->paginated($items->through(fn (AssetCatalogItem $item) => $this->formatItem($item)));
    }

    public function store(Request $request, CloudinaryService $cloudinary): JsonResponse
    {
        $this->authorizeAccess($request, 'write');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'category' => ['required', 'string', Rule::in(array_keys(EmployeeAsset::CATEGORIES))],
            'asset_code' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:150'],
            'brand_model' => ['nullable', 'string', 'max:150'],
            'default_condition' => ['nullable', 'string', Rule::in(array_keys(EmployeeAsset::CONDITIONS))],
            'estimated_value' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:10240'],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif', 'max:10240'],
        ]);

        $tenantId = (int) (tenant_id() ?: $request->user()?->tenant_id);
        $uploadedUrls = $this->uploadImagesToCloudinary($request, $cloudinary, $tenantId);

        $item = AssetCatalogItem::query()->create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'category' => $data['category'],
            'asset_code' => $data['asset_code'] ?? null,
            'serial_number' => $data['serial_number'] ?? null,
            'brand_model' => $data['brand_model'] ?? null,
            'default_condition' => $data['default_condition'] ?? 'new',
            'estimated_value' => (float) ($data['estimated_value'] ?? 0),
            'image_url' => $uploadedUrls[0] ?? null,
            'images' => $uploadedUrls,
            'notes' => $data['notes'] ?? null,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
        ]);

        return $this->success($this->formatItem($item), 'Artigo registado no catálogo com sucesso.', 201);
    }

    public function update(Request $request, AssetCatalogItem $catalogItem, CloudinaryService $cloudinary): JsonResponse
    {
        $this->authorizeAccess($request, 'write');

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:190'],
            'category' => ['sometimes', 'required', 'string', Rule::in(array_keys(EmployeeAsset::CATEGORIES))],
            'asset_code' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:150'],
            'brand_model' => ['nullable', 'string', 'max:150'],
            'default_condition' => ['nullable', 'string', Rule::in(array_keys(EmployeeAsset::CONDITIONS))],
            'estimated_value' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'remove_images' => ['nullable', 'array'],
            'remove_images.*' => ['string'],
            'image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:10240'],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif', 'max:10240'],
        ]);

        $tenantId = (int) ($catalogItem->tenant_id ?: tenant_id());
        $existingImages = is_array($catalogItem->images) ? $catalogItem->images : array_filter([$catalogItem->image_url]);

        if (! empty($data['remove_images'])) {
            $removeSet = array_flip($data['remove_images']);
            $existingImages = array_values(array_filter($existingImages, fn ($url) => ! isset($removeSet[$url])));
        }

        $newUrls = $this->uploadImagesToCloudinary($request, $cloudinary, $tenantId);
        $mergedImages = array_values(array_unique(array_merge($existingImages, $newUrls)));

        unset($data['image'], $data['images'], $data['remove_images']);
        $data['images'] = $mergedImages;
        $data['image_url'] = $mergedImages[0] ?? null;

        $catalogItem->update($data);

        return $this->success($this->formatItem($catalogItem->fresh()), 'Artigo atualizado com sucesso.');
    }

    public function destroy(Request $request, AssetCatalogItem $catalogItem): JsonResponse
    {
        $this->authorizeAccess($request, 'write');
        $catalogItem->delete();

        return $this->success(null, 'Artigo removido do catálogo.');
    }

    /**
     * @return array<int, string>
     */
    private function uploadImagesToCloudinary(Request $request, CloudinaryService $cloudinary, int $tenantId): array
    {
        $files = [];
        if ($request->hasFile('image')) {
            $files[] = $request->file('image');
        }
        if ($request->hasFile('images')) {
            foreach ((array) $request->file('images') as $f) {
                if ($f) {
                    $files[] = $f;
                }
            }
        }

        $urls = [];
        $folder = 'humancore/tenants/'.$tenantId.'/assets';
        foreach ($files as $file) {
            $upload = $cloudinary->upload($file, $folder, 'image');
            $url = $upload['url'] ?? '';
            if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    private function formatItem(AssetCatalogItem $item): array
    {
        $images = is_array($item->images) ? $item->images : array_values(array_filter([$item->image_url]));

        return [
            'id' => $item->id,
            'tenant_id' => $item->tenant_id,
            'name' => $item->name,
            'category' => $item->category,
            'category_label' => EmployeeAsset::CATEGORIES[$item->category] ?? $item->category,
            'asset_code' => $item->asset_code,
            'serial_number' => $item->serial_number,
            'brand_model' => $item->brand_model,
            'default_condition' => $item->default_condition,
            'default_condition_label' => EmployeeAsset::CONDITIONS[$item->default_condition] ?? $item->default_condition,
            'estimated_value' => (float) $item->estimated_value,
            'image_url' => $item->image_url ?: ($images[0] ?? null),
            'images' => $images,
            'notes' => $item->notes,
            'is_active' => (bool) $item->is_active,
            'created_at' => $item->created_at?->toIso8601String(),
        ];
    }

    private function authorizeAccess(Request $request, string $mode): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401);
        }

        if ($user->hasAnyRole(['super-admin', 'admin', 'hr-manager', 'manager'])) {
            return;
        }

        $allowed = $mode === 'view'
            ? ($user->can('view_any_employee') || $user->can('view_employee'))
            : ($user->can('update_employee') || $user->can('create_employee'));

        if (! $allowed) {
            abort(403, 'Sem permissão para gerir catálogo de artigos.');
        }
    }
}
