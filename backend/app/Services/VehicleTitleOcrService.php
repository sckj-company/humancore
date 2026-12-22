<?php

namespace App\Services;

use App\Exceptions\IdentityDocumentOcrException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class VehicleTitleOcrService
{
    private const MAX_PROVIDER_IMAGES = 3;

    private const MAX_PROVIDER_IMAGE_BYTES = 12 * 1024 * 1024;

    private const MAX_IMAGE_DIMENSION = 1800;

    private const MAX_IMAGE_PIXELS = 20_000_000;

    private const MAX_COMPLETION_TOKENS = 600;

    private const OCR_PROMPT = 'Extract visible fields from this Vehicle Title / Livrete / Título de Registo de Propriedade (especially Angola/Portugal vehicle registration documents). Never guess; use null if unreadable. Return JSON only with keys: license_plate, brand, model, year, first_registration_date, color, chassis_number, engine_number, fuel_type, engine_capacity, seats, gross_weight, vehicle_category, title_number, owner_name, owner_tax_id, registration_date. Format dates YYYY-MM-DD, year and seats as numbers if possible, fuel_type in Portuguese (e.g. Gasolina, Gasóleo, Eléctrico, Híbrido, GPL).';

    public function extract(UploadedFile $file): array
    {
        $mimeType = $file->getMimeType();
        $path = $file->getRealPath();
        if (! is_string($path)) {
            throw new IdentityDocumentOcrException('Não foi possível abrir o documento enviado.');
        }

        $temporaryDirectory = null;
        try {
            $images = match ($mimeType) {
                'image/png', 'image/jpeg', 'image/webp' => [[
                    'mime_type' => $mimeType,
                    'contents' => file_get_contents($path) ?: throw new IdentityDocumentOcrException('Não foi possível ler a imagem enviada.'),
                ]],
                'application/pdf' => $this->pdfPagesAsImages($path, $temporaryDirectory),
                default => throw new IdentityDocumentOcrException('Formato não suportado. Envie uma imagem (PNG, JPEG, WEBP) ou um documento PDF.'),
            };

            $images = array_map(fn (array $page) => $this->prepareImage($page['contents']), $images);

            return $this->extractFieldsWithGroq($images);
        } finally {
            if ($temporaryDirectory !== null) {
                File::deleteDirectory($temporaryDirectory);
            }
        }
    }

    private function pdfPagesAsImages(string $path, ?string &$temporaryDirectory): array
    {
        $info = new Process(['pdfinfo', $path]);
        $info->setTimeout(20);
        try {
            $info->run();
        } catch (\RuntimeException $exception) {
            throw new IdentityDocumentOcrException('A conversão de PDF não está disponível no servidor.', previous: $exception);
        }
        if (! $info->isSuccessful() || preg_match('/^Pages:\s+(\d+)/mi', $info->getOutput(), $matches) !== 1) {
            throw new IdentityDocumentOcrException('Não foi possível ler as páginas deste PDF. Verifique se o ficheiro não está protegido por palavra-passe.');
        }

        $pageCount = (int) $matches[1];
        $maxPages = min(self::MAX_PROVIDER_IMAGES, max(1, (int) config('services.groq.max_pdf_pages', self::MAX_PROVIDER_IMAGES)));
        $pagesToRender = max(1, min($pageCount, $maxPages));

        $temporaryDirectory = sys_get_temp_dir().'/humancore-vehicle-ocr-'.Str::uuid();
        File::makeDirectory($temporaryDirectory, 0700, true);
        $prefix = $temporaryDirectory.'/page';

        $render = new Process(['pdftoppm', '-f', '1', '-l', (string) $pagesToRender, '-jpeg', '-scale-to', (string) self::MAX_IMAGE_DIMENSION, $path, $prefix]);
        $render->setTimeout(45);
        try {
            $render->run();
        } catch (\RuntimeException $exception) {
            throw new IdentityDocumentOcrException('A conversão de PDF não está disponível no servidor.', previous: $exception);
        }
        if (! $render->isSuccessful()) {
            throw new IdentityDocumentOcrException('Não foi possível converter as páginas do PDF para leitura.');
        }

        $pagePaths = glob($prefix.'-*.jpg') ?: [];
        sort($pagePaths, SORT_NATURAL);
        if (empty($pagePaths)) {
            throw new IdentityDocumentOcrException('Não foi possível preparar as páginas do PDF para leitura.');
        }

        $images = [];
        foreach ($pagePaths as $pagePath) {
            $contents = file_get_contents($pagePath);
            if ($contents !== false) {
                $images[] = ['mime_type' => 'image/jpeg', 'contents' => $contents];
            }
        }

        return $images;
    }

    private function extractFieldsWithGroq(array $images): array
    {
        $maxImageBytes = min(self::MAX_PROVIDER_IMAGE_BYTES, max(1, (int) config(
            'services.groq.max_image_bytes',
            self::MAX_PROVIDER_IMAGE_BYTES,
        )));
        $totalImageBytes = array_sum(array_map(fn (array $image) => strlen($image['contents']), $images));
        if ($totalImageBytes > $maxImageBytes) {
            throw new IdentityDocumentOcrException('O documento excede o limite de tamanho para leitura automática.');
        }

        $content = [[
            'type' => 'text',
            'text' => self::OCR_PROMPT,
        ]];

        foreach ($images as $image) {
            $content[] = [
                'type' => 'image_url',
                'image_url' => [
                    'url' => 'data:'.$image['mime_type'].';base64,'.base64_encode($image['contents']),
                ],
            ];
        }

        $baseUrl = rtrim((string) config('services.groq.base_url'), '/');
        $response = Http::timeout(90)
            ->connectTimeout(10)
            ->withToken((string) config('services.groq.key'))
            ->post($baseUrl.'/chat/completions', [
                'model' => config('services.groq.model'),
                'temperature' => 0,
                'max_completion_tokens' => self::MAX_COMPLETION_TOKENS,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'user', 'content' => $content],
                ],
            ])
            ->throw();

        $answer = $response->json('choices.0.message.content');
        if (! is_string($answer) || trim($answer) === '') {
            throw new IdentityDocumentOcrException('A resposta do serviço de leitura está vazia ou inválida.');
        }

        $fields = json_decode($answer, true);
        if (! is_array($fields)) {
            throw new IdentityDocumentOcrException('Não foi possível interpretar os dados lidos do Título do Veículo.');
        }

        return $this->normalizeExtractedFields($fields);
    }

    private function prepareImage(string $contents): array
    {
        $imageInfo = getimagesizefromstring($contents);
        if ($imageInfo === false || ! isset($imageInfo[0], $imageInfo[1])) {
            throw new IdentityDocumentOcrException('A imagem enviada não é válida.');
        }

        [$width, $height] = [(int) $imageInfo[0], (int) $imageInfo[1]];
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_IMAGE_PIXELS) {
            throw new IdentityDocumentOcrException('A resolução da imagem excede o limite para processamento.');
        }

        $source = imagecreatefromstring($contents);
        if ($source === false) {
            throw new IdentityDocumentOcrException('Não foi possível descodificar a imagem.');
        }

        $scale = min(1, self::MAX_IMAGE_DIMENSION / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($targetWidth, $targetHeight);

        try {
            $white = imagecolorallocate($target, 255, 255, 255);
            imagefill($target, 0, 0, $white);
            imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
            ob_start();
            imagejpeg($target, null, 78);
            $jpeg = ob_get_clean();
        } finally {
            imagedestroy($source);
            imagedestroy($target);
        }

        if (! is_string($jpeg) || $jpeg === '') {
            throw new IdentityDocumentOcrException('Não foi possível preparar a imagem para leitura.');
        }

        return ['mime_type' => 'image/jpeg', 'contents' => $jpeg];
    }

    private function normalizeExtractedFields(array $data): array
    {
        $stringKeys = [
            'license_plate',
            'brand',
            'model',
            'year',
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
        ];

        $vehicleDetails = [];
        foreach ($stringKeys as $key) {
            $val = $data[$key] ?? null;
            if (is_int($val) || is_float($val)) {
                $vehicleDetails[$key] = (string) $val;
            } elseif (is_string($val) && trim($val) !== '') {
                $vehicleDetails[$key] = trim($val);
            }
        }

        foreach (['first_registration_date', 'registration_date'] as $dateKey) {
            $val = $data[$dateKey] ?? null;
            if (is_string($val)) {
                $normalized = $this->normalizeDate($val);
                if ($normalized !== null) {
                    $vehicleDetails[$dateKey] = $normalized;
                }
            }
        }

        if (isset($vehicleDetails['license_plate'])) {
            $vehicleDetails['license_plate'] = strtoupper($vehicleDetails['license_plate']);
        }
        if (isset($vehicleDetails['chassis_number'])) {
            $vehicleDetails['chassis_number'] = strtoupper((string) preg_replace('/\s+/', '', $vehicleDetails['chassis_number']));
        }
        if (isset($vehicleDetails['engine_number'])) {
            $vehicleDetails['engine_number'] = strtoupper((string) preg_replace('/\s+/', '', $vehicleDetails['engine_number']));
        }

        $brandModel = trim(implode(' ', array_filter([
            $vehicleDetails['brand'] ?? null,
            $vehicleDetails['model'] ?? null,
        ])));

        $suggestedName = trim(implode(' ', array_filter([
            $brandModel !== '' ? $brandModel : null,
            isset($vehicleDetails['license_plate']) ? "({$vehicleDetails['license_plate']})" : null,
        ])));

        return [
            'vehicle_details' => $vehicleDetails,
            'name' => $suggestedName !== '' ? $suggestedName : null,
            'brand_model' => $brandModel !== '' ? $brandModel : null,
            'asset_code' => $vehicleDetails['license_plate'] ?? null,
            'serial_number' => $vehicleDetails['chassis_number'] ?? null,
        ];
    }

    private function normalizeDate(string $value): ?string
    {
        if (preg_match('/\b(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})\b/u', $value, $match) === 1) {
            $day = (int) $match[1];
            $month = (int) $match[2];
            $year = (int) $match[3];
        } elseif (preg_match('/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/u', $value, $match) === 1) {
            $year = (int) $match[1];
            $month = (int) $match[2];
            $day = (int) $match[3];
        } else {
            return null;
        }

        return checkdate($month, $day, $year)
            ? sprintf('%04d-%02d-%02d', $year, $month, $day)
            : null;
    }
}
