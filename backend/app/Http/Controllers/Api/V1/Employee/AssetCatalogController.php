<?php

namespace App\Http\Controllers\Api\V1\Employee;

use App\Exceptions\IdentityDocumentOcrException;
use App\Http\Controllers\Api\V1\BaseController;
use App\Models\AssetCatalogItem;
use App\Models\EmployeeAsset;
use App\Models\Tenant;
use App\Services\CloudinaryService;
use App\Services\DocumentStorageService;
use App\Services\VehicleTitleOcrService;
use App\Support\PdfDocument;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

    public function store(Request $request, CloudinaryService $cloudinary, DocumentStorageService $storage): JsonResponse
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
            'vehicle_details' => ['nullable'],
            'image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:10240'],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif', 'max:10240'],
            'title_document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
        ]);

        $tenantId = (int) (tenant_id() ?: $request->user()?->tenant_id);
        $uploadedUrls = $this->uploadImagesToCloudinary($request, $cloudinary, $tenantId);
        $vehicleDetails = $this->parseVehicleDetails($request->input('vehicle_details'));

        $titleDoc = null;
        if ($request->hasFile('title_document')) {
            $titleDoc = $storage->storeFromRequest(
                request: $request,
                fileField: 'title_document',
                localDir: 'asset-titles/tenant-'.$tenantId,
                cloudinaryFolder: 'humancore/tenants/'.$tenantId.'/assets/titles',
                prefix: 'vehicle_title_',
                mimes: 'pdf,jpg,jpeg,png,webp',
                maxKb: 15360,
            );
        }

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
            'title_document_path' => $titleDoc['path'] ?? null,
            'title_document_name' => $titleDoc['name'] ?? null,
            'title_document_mime' => $titleDoc['mime'] ?? null,
            'title_document_size' => $titleDoc['size'] ?? null,
            'title_document_uploaded_at' => $titleDoc ? now() : null,
            'vehicle_details' => $vehicleDetails,
            'notes' => $data['notes'] ?? null,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
        ]);

        return $this->success($this->formatItem($item), 'Artigo registado no catálogo com sucesso.', 201);
    }

    public function update(Request $request, AssetCatalogItem $catalogItem, CloudinaryService $cloudinary, DocumentStorageService $storage): JsonResponse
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
            'vehicle_details' => ['nullable'],
            'remove_title_document' => ['nullable', 'boolean'],
            'remove_images' => ['nullable', 'array'],
            'remove_images.*' => ['string'],
            'image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:10240'],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif', 'max:10240'],
            'title_document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
        ]);

        $tenantId = (int) ($catalogItem->tenant_id ?: tenant_id());
        $existingImages = is_array($catalogItem->images) ? $catalogItem->images : array_filter([$catalogItem->image_url]);

        if (! empty($data['remove_images'])) {
            $removeSet = array_flip($data['remove_images']);
            $existingImages = array_values(array_filter($existingImages, fn ($url) => ! isset($removeSet[$url])));
        }

        $newUrls = $this->uploadImagesToCloudinary($request, $cloudinary, $tenantId);
        $mergedImages = array_values(array_unique(array_merge($existingImages, $newUrls)));

        unset($data['image'], $data['images'], $data['remove_images'], $data['title_document'], $data['remove_title_document']);
        $data['images'] = $mergedImages;
        $data['image_url'] = $mergedImages[0] ?? null;

        if ($request->has('vehicle_details')) {
            $data['vehicle_details'] = $this->parseVehicleDetails($request->input('vehicle_details'));
        }

        $previousTitlePath = $catalogItem->title_document_path;
        if ($request->hasFile('title_document')) {
            $titleDoc = $storage->storeFromRequest(
                request: $request,
                fileField: 'title_document',
                localDir: 'asset-titles/tenant-'.$tenantId,
                cloudinaryFolder: 'humancore/tenants/'.$tenantId.'/assets/titles',
                prefix: 'vehicle_title_',
                mimes: 'pdf,jpg,jpeg,png,webp',
                maxKb: 15360,
            );
            if ($titleDoc) {
                $data['title_document_path'] = $titleDoc['path'];
                $data['title_document_name'] = $titleDoc['name'];
                $data['title_document_mime'] = $titleDoc['mime'];
                $data['title_document_size'] = $titleDoc['size'] ?? null;
                $data['title_document_uploaded_at'] = now();
                if ($previousTitlePath && $previousTitlePath !== $titleDoc['path']) {
                    $storage->delete($previousTitlePath);
                }
            }
        } elseif ($request->boolean('remove_title_document') && $previousTitlePath) {
            $storage->delete($previousTitlePath);
            $data['title_document_path'] = null;
            $data['title_document_name'] = null;
            $data['title_document_mime'] = null;
            $data['title_document_size'] = null;
            $data['title_document_uploaded_at'] = null;
        }

        $catalogItem->update($data);

        return $this->success($this->formatItem($catalogItem->fresh()), 'Artigo atualizado com sucesso.');
    }

    public function ocrVehicleTitle(Request $request, VehicleTitleOcrService $ocr): JsonResponse
    {
        $this->authorizeAccess($request, 'write');

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:12288'],
        ]);

        if (blank(config('services.groq.key'))) {
            return $this->error('O serviço de leitura automática do Título do Veículo não está configurado.', 503);
        }

        try {
            $extracted = $ocr->extract($validated['file']);
            if ($tid = tenant_id()) {
                app(\App\Services\SaaS\PlanEntitlementService::class)->recordMonthlyUsage((int) $tid, 'ocr_requests', 1);
            }

            return $this->success($extracted, 'Dados extraídos do Título do Veículo com sucesso.');
        } catch (IdentityDocumentOcrException $exception) {
            Log::warning('Groq could not process vehicle title document', [
                'reason' => $exception->getMessage(),
                'mime_type' => $validated['file']->getMimeType(),
                'size_bytes' => $validated['file']->getSize(),
            ]);

            return $this->error(
                'Não foi possível ler automaticamente este documento. Detalhe: '.$exception->getMessage(),
                422,
            );
        } catch (RequestException $exception) {
            Log::warning('Groq vehicle title OCR HTTP error', [
                'http_status' => $exception->response->status(),
            ]);

            return $this->error(
                'O serviço de leitura respondeu com erro HTTP '.$exception->response->status().'. Tente novamente mais tarde.',
                $exception->response->status() === 429 ? 429 : 502,
            );
        } catch (ConnectionException $exception) {
            Log::warning('Could not connect to Groq vehicle title OCR service', [
                'reason' => $exception->getMessage(),
            ]);

            return $this->error('Não foi possível ligar ao serviço de leitura neste momento.', 502);
        }
    }

    public function downloadTitleDocument(Request $request, AssetCatalogItem $catalogItem, DocumentStorageService $storage): Response|StreamedResponse|JsonResponse
    {
        $this->authorizeAccess($request, 'view');

        if (! $catalogItem->title_document_path) {
            return $this->error('Documento do título do veículo não encontrado.', 404);
        }

        $inline = $request->boolean('inline', true);
        $fallback = $catalogItem->title_document_name ?: "titulo-veiculo-{$catalogItem->id}.pdf";

        return $storage->download($catalogItem->title_document_path, $fallback, $inline);
    }

    public function vehicleRegulationTemplatePdf(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->authorizeAccess($request, 'view');

        $tenant = Tenant::query()->findOrFail(tenant_id() ?: $request->user()?->tenant_id);
        $catalogItem = null;
        if ($request->filled('catalog_item_id')) {
            $catalogItem = AssetCatalogItem::query()->find($request->integer('catalog_item_id'));
        }

        return $this->renderVehicleRegulationPdf($request, $tenant, $catalogItem);
    }

    public function vehicleRegulationPdf(Request $request, AssetCatalogItem $catalogItem): \Symfony\Component\HttpFoundation\Response
    {
        $this->authorizeAccess($request, 'view');

        $tenant = Tenant::query()->findOrFail($catalogItem->tenant_id ?: tenant_id() ?: $request->user()?->tenant_id);

        return $this->renderVehicleRegulationPdf($request, $tenant, $catalogItem);
    }

    private function renderVehicleRegulationPdf(
        Request $request,
        Tenant $tenant,
        ?AssetCatalogItem $catalogItem = null,
    ): \Symfony\Component\HttpFoundation\Response {
        $details = is_array($catalogItem?->vehicle_details) ? $catalogItem->vehicle_details : [];

        $licensePlate = trim((string) ($request->input('license_plate') ?: ($details['license_plate'] ?? $catalogItem?->asset_code ?? '')));
        $brandModel = trim(implode(' ', array_filter([
            $details['brand'] ?? null,
            $details['model'] ?? null,
        ])));
        $vehicleModel = trim((string) ($request->input('vehicle_model') ?: ($brandModel !== '' ? $brandModel : ($catalogItem?->brand_model ?? $catalogItem?->name ?? ''))));
        $departmentName = trim((string) $request->input('department', ''));
        $driverName = trim((string) $request->input('driver_name', ''));
        $driverLicense = trim((string) $request->input('driver_license', ''));
        $rawInsuranceExpiry = (string) ($request->input('insurance_expiry') ?: ($details['insurance_expiry'] ?? ''));
        $insuranceExpiry = '';
        if (trim($rawInsuranceExpiry) !== '') {
            try {
                $insuranceExpiry = \Carbon\Carbon::parse($rawInsuranceExpiry)->format('d/m/Y');
            } catch (\Throwable) {
                $insuranceExpiry = trim($rawInsuranceExpiry);
            }
        }

        $publicationDate = $request->input('publication_date') ?: now()->toDateString();
        $fuelStandard = trim((string) $request->input('fuel_standard', '8'));
        $compensationRate = trim((string) $request->input('compensation_rate', '30%'));

        $pdf = PdfDocument::make('pdf.vehicle-regulation', [
            'tenant' => $tenant,
            'companyName' => $tenant->name,
            'licensePlate' => $licensePlate,
            'vehicleModel' => $vehicleModel,
            'departmentName' => $departmentName,
            'driverName' => $driverName,
            'driverLicense' => $driverLicense,
            'insuranceExpiry' => $insuranceExpiry,
            'publicationDate' => $publicationDate,
            'fuelStandard' => $fuelStandard !== '' ? $fuelStandard : '8',
            'compensationRate' => $compensationRate !== '' ? $compensationRate : '30%',
        ], 'a4', 'portrait', 'bilingual');

        $slug = $licensePlate !== ''
            ? preg_replace('/[^A-Za-z0-9_-]+/', '-', $licensePlate)
            : 'modelo';

        return $pdf->download("regulamento-veiculo-{$slug}.pdf");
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

    private function parseVehicleDetails(mixed $raw): ?array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }
        if (! is_array($raw)) {
            return null;
        }

        $allowed = [
            'license_plate',
            'brand',
            'model',
            'year',
            'first_registration_date',
            'color',
            'chassis_number',
            'engine_number',
            'fuel_type',
            'engine_capacity',
            'seats',
            'gross_weight',
            'vehicle_category',
            'title_number',
            'owner_name',
            'owner_tax_id',
            'registration_date',
            'insurance_company',
            'insurance_policy',
            'insurance_expiry',
            'inspection_expiry',
            'mileage',
        ];

        $clean = [];
        foreach ($allowed as $key) {
            if (! array_key_exists($key, $raw)) {
                continue;
            }
            $value = $raw[$key];
            if (is_int($value) || is_float($value)) {
                $clean[$key] = (string) $value;
            } elseif (is_string($value) && trim($value) !== '') {
                $clean[$key] = trim($value);
            }
        }

        return empty($clean) ? null : $clean;
    }

    private function formatItem(AssetCatalogItem $item): array
    {
        $images = is_array($item->images) ? $item->images : array_values(array_filter([$item->image_url]));
        $hasTitleDoc = ! empty($item->title_document_path);
        $isExternalTitleUrl = $hasTitleDoc && (
            str_starts_with($item->title_document_path, 'http://')
            || str_starts_with($item->title_document_path, 'https://')
        );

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
            'has_title_document' => $hasTitleDoc,
            'title_document_url' => $isExternalTitleUrl ? $item->title_document_path : null,
            'title_document_name' => $item->title_document_name,
            'title_document_mime' => $item->title_document_mime,
            'title_document_size' => $item->title_document_size,
            'title_document_uploaded_at' => $item->title_document_uploaded_at?->toIso8601String(),
            'vehicle_details' => is_array($item->vehicle_details) ? $item->vehicle_details : null,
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
