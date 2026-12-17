<?php

namespace App\Http\Controllers\Api\V1\Document;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\V1\Document\StoreEmployeeDocumentRequest;
use App\Http\Resources\V1\EmployeeDocumentResource;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Services\CloudinaryService;
use App\Services\Document\DocxPreviewService;
use App\Services\Report\ModuleReportPdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeDocumentController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', EmployeeDocument::class);

        $user = $request->user();
        $isPrivileged = $user->hasRole('super-admin') || $user->hasRole('admin') || $user->hasRole('hr-manager') || $user->can('view_any_document');
        $scopedToOwn = ! $isPrivileged;
        $allowedDepartmentIds = $user->allowedDepartmentIds();

        $documents = EmployeeDocument::query()
            ->with(['employee', 'verifier:id,name'])
            ->when($scopedToOwn, fn ($q) => $q->where('employee_id', $user->employee_id))
            ->when($allowedDepartmentIds !== null && ! $scopedToOwn, fn ($q) => $q->whereHas('employee', fn ($e) => $e->whereIn('department_id', $allowedDepartmentIds)))
            ->when(
                $isPrivileged && $request->filled('employee_id'),
                fn ($q) => $q->where('employee_id', $request->integer('employee_id'))
            )
            ->when(
                $request->filled('document_type'),
                fn ($q) => $q->where('document_type', $request->string('document_type')->toString())
            )
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 20));

        return $this->paginated(EmployeeDocumentResource::collection($documents));
    }

    public function store(StoreEmployeeDocumentRequest $request, CloudinaryService $cloudinary): JsonResponse
    {
        $validated = $request->validated();

        $employee = Employee::findOrFail($validated['employee_id']);
        $tenantId = tenant_id() ?? $employee->tenant_id;

        $file = $request->file('file');
        $folder = 'humancore/tenants/'.$tenantId.'/documents';
        $uploadResult = $cloudinary->upload($file, $folder, 'auto');
        $url = (string) ($uploadResult['url'] ?? '');
        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            return $this->error('Falha ao obter URL do Cloudinary. O documento não foi guardado localmente.', 502);
        }

        $document = EmployeeDocument::create([
            'employee_id' => $validated['employee_id'],
            'tenant_id' => $tenantId,
            'uploader_id' => $request->user()->id,
            'name' => $validated['name'],
            'document_type' => $validated['document_type'],
            'file_path' => $url,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'file_size' => $uploadResult['bytes'] ?? $file->getSize(),
            'expiry_date' => $validated['expiry_date'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'is_confidential' => $request->boolean('is_confidential', false),
            'is_verified' => false,
        ]);

        return $this->success(
            new EmployeeDocumentResource($document->load(['employee', 'verifier:id,name'])),
            'Documento carregado com sucesso.',
            201
        );
    }

    public function toggleVerify(Request $request, EmployeeDocument $document): JsonResponse
    {
        $user = $request->user();
        if (
            ! $user->hasRole('super-admin')
            && ! $user->can('approve_document')
            && ! $user->can('update_document')
            && ! $user->can('approve_employee')
            && ! $user->can('update_employee')
        ) {
            $this->authorize('view', $document);
            return $this->error('Sem permissão para verificar documentos.', 403);
        }

        $employee = $document->employee;
        $allowedDeptIds = $user->allowedDepartmentIds();
        if ($employee && $allowedDeptIds !== null && ! in_array((int) $employee->department_id, $allowedDeptIds, true)) {
            return $this->error('Sem permissão para verificar documentos fora dos departamentos atribuídos.', 403);
        }

        $data = $request->validate([
            'is_verified' => ['sometimes', 'boolean'],
        ]);

        $verified = array_key_exists('is_verified', $data)
            ? (bool) $data['is_verified']
            : ! ((bool) $document->is_verified);

        $document->update([
            'is_verified' => $verified,
            'verified_by' => $verified ? $user->id : null,
            'verified_at' => $verified ? now() : null,
        ]);

        return $this->success(
            new EmployeeDocumentResource($document->fresh()->load(['employee', 'verifier:id,name'])),
            $verified ? 'Documento verificado e aprovado.' : 'Verificação do documento removida.',
        );
    }

    public function download(Request $request, EmployeeDocument $document): StreamedResponse|JsonResponse|Response|RedirectResponse
    {
        $this->authorize('view', $document);

        $fileName = $document->original_name ?? $document->name;
        $inline = $request->boolean('inline');
        $disposition = $inline ? 'inline' : 'attachment';

        if (str_starts_with($document->file_path ?? '', 'http://') || str_starts_with($document->file_path ?? '', 'https://')) {
            if ($inline) {
                try {
                    $remote = Http::timeout(25)->get($document->file_path);
                    if ($remote->successful()) {
                        $contentType = $document->mime_type ?: ($remote->header('Content-Type') ?: 'application/octet-stream');

                        return response($remote->body(), 200, [
                            'Content-Type' => $contentType,
                            'Content-Disposition' => 'inline; filename="'.addslashes($fileName).'"',
                            'Cache-Control' => 'private, max-age=300',
                        ]);
                    }
                } catch (\Throwable) {
                    // Fallback to error response below
                }

                return $this->error('Não foi possível carregar o ficheiro remoto para pré-visualização.', 502);
            }

            // Use Cloudinary fl_attachment flag only for forced downloads
            if (str_contains($document->file_path, 'cloudinary.com') && str_contains($document->file_path, '/upload/')) {
                $cleanName = pathinfo($fileName, PATHINFO_FILENAME);
                $cleanName = preg_replace('/[^A-Za-z0-9_-]/', '_', $cleanName) ?: 'download';
                $attachmentUrl = preg_replace('#/upload/(v\d+/)?#', '/upload/fl_attachment:'.$cleanName.'/$1', $document->file_path, 1);
                if ($attachmentUrl) {
                    return redirect()->away($attachmentUrl);
                }
            }

            return redirect()->away($document->file_path);
        }

        $publicFile = public_path(ltrim($document->file_path, '/'));
        if (file_exists($publicFile)) {
            if ($inline) {
                return response()->file($publicFile, [
                    'Content-Type' => $document->mime_type ?: 'application/octet-stream',
                    'Content-Disposition' => 'inline; filename="'.addslashes($fileName).'"',
                ]);
            }

            return response()->download($publicFile, $fileName);
        }

        if (Storage::disk('local')->exists($document->file_path)) {
            if ($inline) {
                $bytes = Storage::disk('local')->get($document->file_path);
                if ($bytes !== null) {
                    return response($bytes, 200, [
                        'Content-Type' => $document->mime_type ?: 'application/octet-stream',
                        'Content-Disposition' => 'inline; filename="'.addslashes($fileName).'"',
                    ]);
                }
            }

            return Storage::disk('local')->download(
                $document->file_path,
                $fileName
            );
        }

        if (Storage::disk('public')->exists($document->file_path)) {
            if ($inline) {
                $bytes = Storage::disk('public')->get($document->file_path);
                if ($bytes !== null) {
                    return response($bytes, 200, [
                        'Content-Type' => $document->mime_type ?: 'application/octet-stream',
                        'Content-Disposition' => 'inline; filename="'.addslashes($fileName).'"',
                    ]);
                }
            }

            return Storage::disk('public')->download(
                $document->file_path,
                $fileName
            );
        }

        return $this->error('Ficheiro não encontrado.', 404);
    }

    public function preview(EmployeeDocument $document, DocxPreviewService $docxPreview): JsonResponse
    {
        $this->authorize('view', $document);

        $fileName = strtolower((string) ($document->original_name ?: $document->name ?: $document->file_path));
        $mimeType = strtolower((string) $document->mime_type);
        $isDocx = str_ends_with($fileName, '.docx')
            || str_contains($mimeType, 'officedocument.wordprocessingml.document')
            || str_ends_with(strtolower((string) $document->file_path), '.docx');

        if (! $isDocx) {
            return $this->error('A pré-visualização estruturada de texto é exclusiva para documentos .docx.', 422);
        }

        $binary = $this->resolveDocumentBinary($document);
        if ($binary === null) {
            return $this->error('Não foi possível carregar o ficheiro .docx para pré-visualização.', 404);
        }

        try {
            $parsed = $docxPreview->convertBinaryToHtml($binary);
        } catch (\Throwable $e) {
            return $this->error('Não foi possível processar o documento .docx: '.$e->getMessage(), 422);
        }

        return $this->success([
            'id' => $document->id,
            'name' => $document->name,
            'original_name' => $document->original_name,
            'mime_type' => $document->mime_type,
            'format' => 'docx',
            ...$parsed,
        ]);
    }

    protected function resolveDocumentBinary(EmployeeDocument $document): ?string
    {
        $path = (string) ($document->file_path ?? '');
        if ($path === '') {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            try {
                $contents = @file_get_contents($path);

                return $contents !== false ? $contents : null;
            } catch (\Throwable) {
                return null;
            }
        }

        $publicFile = public_path(ltrim($path, '/'));
        if (file_exists($publicFile)) {
            $contents = @file_get_contents($publicFile);

            return $contents !== false ? $contents : null;
        }

        if (Storage::disk('local')->exists($path)) {
            return Storage::disk('local')->get($path);
        }

        if (Storage::disk('public')->exists($path)) {
            return Storage::disk('public')->get($path);
        }

        return null;
    }

    public function destroy(EmployeeDocument $document, CloudinaryService $cloudinary): JsonResponse
    {
        $this->authorize('delete', $document);

        if (str_starts_with($document->file_path ?? '', 'http://') || str_starts_with($document->file_path ?? '', 'https://')) {
            $cloudinary->delete($document->file_path);
        } else {
            $publicFile = public_path(ltrim($document->file_path, '/'));
            if (file_exists($publicFile)) {
                @unlink($publicFile);
            } elseif (Storage::disk('local')->exists($document->file_path)) {
                Storage::disk('local')->delete($document->file_path);
            }
        }

        $document->delete();

        return $this->success(null, 'Documento eliminado com sucesso.');
    }

    public function reportPdf(Request $request, ModuleReportPdfService $pdfService): SymfonyResponse
    {
        $this->authorize('viewAny', EmployeeDocument::class);

        $user = $request->user();
        $isPrivileged = $user->hasRole('super-admin') || $user->hasRole('admin') || $user->hasRole('hr-manager') || $user->can('view_any_document');
        $scopedToOwn = ! $isPrivileged;
        $allowedDepartmentIds = $user->allowedDepartmentIds();
        $ids = array_values(array_filter((array) $request->input('ids', []), fn ($v) => is_numeric($v)));

        $documents = EmployeeDocument::query()
            ->with(['employee:id,first_name,last_name,employee_code,department_id'])
            ->when($scopedToOwn, fn ($q) => $q->where('employee_id', $user->employee_id))
            ->when($allowedDepartmentIds !== null && ! $scopedToOwn, fn ($q) => $q->whereHas('employee', fn ($e) => $e->whereIn('department_id', $allowedDepartmentIds)))
            ->when(count($ids) > 0, fn ($q) => $q->whereIn('id', $ids))
            ->when($isPrivileged && $request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('document_type'), fn ($q) => $q->where('document_type', (string) $request->input('document_type')))
            ->orderByDesc('created_at')
            ->get();

        $rows = $documents->map(fn (EmployeeDocument $d) => [
            $d->employee?->employee_code ?? '—',
            $d->employee?->full_name ?? "#{$d->employee_id}",
            $d->title,
            $d->document_type,
            $d->expires_at?->format('d/m/Y') ?? '—',
            $d->is_verified ? 'Verificado' : 'Por verificar',
        ])->values()->all();

        return $pdfService->download(
            request: $request,
            title: 'Relatório de Documentos',
            subtitle: 'Arquivo documental dos funcionários',
            filename: 'relatorio-documentos-'.now()->format('Ymd-His').'.pdf',
            columns: [
                ['label' => 'Código'],
                ['label' => 'Funcionário'],
                ['label' => 'Título'],
                ['label' => 'Tipo'],
                ['label' => 'Validade'],
                ['label' => 'Verificação'],
            ],
            rows: $rows,
            isSelectedScope: count($ids) > 0,
            filtersSummary: [
                'Tipo' => (string) ($request->input('document_type') ?? ''),
            ],
            totals: [
                ['label' => 'Total de Documentos', 'value' => (string) count($rows)],
            ],
        );
    }
}
