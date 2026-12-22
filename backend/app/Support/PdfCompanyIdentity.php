<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Tenant;
use App\Services\Tenant\TenantManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class PdfCompanyIdentity
{
    /**
     * @var array<int, ?Branch>
     */
    private static array $branchCache = [];

    /**
     * Resolve organized company & branch identity data from PDF view data.
     * Always stores/reads logos as URLs; fetches transiently to data URI with
     * short timeout + cache solely for DomPDF rendering without persisting images.
     *
     * @param  array<string, mixed>  $data
     * @return array{
     *     name: string,
     *     branch_name: ?string,
     *     branch_code: ?string,
     *     is_headquarter: bool,
     *     logo_url: ?string,
     *     logo_src: ?string,
     *     tax_id: ?string,
     *     inss_number: ?string,
     *     address: ?string,
     *     city: ?string,
     *     province: ?string,
     *     country: ?string,
     *     postal_code: ?string,
     *     address_line: ?string,
     *     phone: ?string,
     *     email: ?string,
     *     website: ?string,
     *     contacts_line: ?string,
     *     fiscal_line: ?string,
     * }
     */
    public static function resolveFromViewData(array $data): array
    {
        $tenant = self::resolveTenant($data);
        $branch = self::resolveBranch($data);

        return self::fromModels($tenant, $branch);
    }

    /**
     * @return array{
     *     name: string,
     *     branch_name: ?string,
     *     branch_code: ?string,
     *     is_headquarter: bool,
     *     logo_url: ?string,
     *     logo_src: ?string,
     *     tax_id: ?string,
     *     inss_number: ?string,
     *     address: ?string,
     *     city: ?string,
     *     province: ?string,
     *     country: ?string,
     *     postal_code: ?string,
     *     address_line: ?string,
     *     phone: ?string,
     *     email: ?string,
     *     website: ?string,
     *     contacts_line: ?string,
     *     fiscal_line: ?string,
     * }
     */
    public static function fromModels(?Tenant $tenant, ?Branch $branch = null): array
    {
        $name = self::clean($tenant?->name) ?? (string) config('app.name', 'HumanCore');
        $branchName = self::clean($branch?->name);
        $branchCode = self::clean($branch?->code);
        $isHeadquarter = (bool) ($branch?->is_headquarter ?? false);

        $logoUrl = self::clean($branch?->logo_path) ?? self::clean($tenant?->logo_path);
        $logoSrc = self::resolveLogoDataUri($logoUrl);

        $hasBranchAddress = $branch && (
            filled($branch->address)
            || filled($branch->city)
            || filled($branch->province)
            || filled($branch->postal_code)
            || filled($branch->country)
        );

        $address = $hasBranchAddress
            ? (self::clean($branch?->address) ?? self::clean($tenant?->address))
            : self::clean($tenant?->address);
        $city = $hasBranchAddress
            ? (self::clean($branch?->city) ?? self::clean($tenant?->city))
            : self::clean($tenant?->city);
        $province = $hasBranchAddress
            ? (self::clean($branch?->province) ?? self::clean($tenant?->province))
            : self::clean($tenant?->province);
        $country = $hasBranchAddress
            ? (self::clean($branch?->country) ?? self::clean($tenant?->country))
            : self::clean($tenant?->country);
        $postalCode = $hasBranchAddress
            ? (self::clean($branch?->postal_code) ?? self::clean($tenant?->postal_code))
            : self::clean($tenant?->postal_code);

        $addressParts = [];
        foreach ([$address, $postalCode, $city, $province, $country] as $part) {
            if ($part === null) {
                continue;
            }
            $alreadyPresent = false;
            foreach ($addressParts as $existing) {
                if (mb_strtolower($existing) === mb_strtolower($part)) {
                    $alreadyPresent = true;
                    break;
                }
            }
            if (! $alreadyPresent) {
                $addressParts[] = $part;
            }
        }
        $addressLine = $addressParts !== [] ? implode(', ', $addressParts) : null;

        $phone = self::clean($branch?->phone) ?? self::clean($tenant?->phone);
        $email = self::clean($branch?->email) ?? self::clean($tenant?->email);
        $website = self::clean($branch?->website) ?? self::clean($tenant?->website);

        $contactParts = [];
        if ($phone !== null) {
            $contactParts[] = 'Tel: '.$phone;
        }
        if ($email !== null) {
            $contactParts[] = 'Email: '.$email;
        }
        if ($website !== null) {
            $contactParts[] = 'Web: '.$website;
        }
        $contactsLine = $contactParts !== [] ? implode(' | ', $contactParts) : null;

        $taxId = self::clean($tenant?->tax_id);
        $inssNumber = self::clean($tenant?->inss_number);

        $fiscalParts = [];
        if ($taxId !== null) {
            $fiscalParts[] = 'NIF: '.$taxId;
        }
        if ($inssNumber !== null) {
            $fiscalParts[] = 'INSS: '.$inssNumber;
        }
        $fiscalLine = $fiscalParts !== [] ? implode(' | ', $fiscalParts) : null;

        return [
            'name' => $name,
            'branch_name' => $branchName,
            'branch_code' => $branchCode,
            'is_headquarter' => $isHeadquarter,
            'logo_url' => $logoUrl,
            'logo_src' => $logoSrc,
            'tax_id' => $taxId,
            'inss_number' => $inssNumber,
            'address' => $address,
            'city' => $city,
            'province' => $province,
            'country' => $country,
            'postal_code' => $postalCode,
            'address_line' => $addressLine,
            'phone' => $phone,
            'email' => $email,
            'website' => $website,
            'contacts_line' => $contactsLine,
            'fiscal_line' => $fiscalLine,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function resolveTenant(array $data): ?Tenant
    {
        if (isset($data['tenant']) && $data['tenant'] instanceof Tenant) {
            return $data['tenant'];
        }

        foreach (['record', 'employee', 'contract', 'leave', 'leaveRequest', 'bonus', 'deduction', 'period', 'asset', 'catalogItem', 'item'] as $key) {
            $value = $data[$key] ?? null;
            if (! $value instanceof Model) {
                continue;
            }
            if ($value->relationLoaded('tenant') && $value->getRelation('tenant') instanceof Tenant) {
                return $value->getRelation('tenant');
            }
            if (isset($value->tenant) && $value->tenant instanceof Tenant) {
                return $value->tenant;
            }
        }

        $activeTenant = app(TenantManager::class)->get();
        if ($activeTenant instanceof Tenant) {
            return $activeTenant;
        }

        $authUser = auth()->user();
        if ($authUser && isset($authUser->tenant) && $authUser->tenant instanceof Tenant) {
            return $authUser->tenant;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function resolveBranch(array $data): ?Branch
    {
        if (isset($data['branch']) && $data['branch'] instanceof Branch) {
            return $data['branch'];
        }

        foreach (['record', 'period', 'employee', 'contract', 'leave', 'leaveRequest', 'bonus', 'deduction', 'asset', 'item'] as $key) {
            $value = $data[$key] ?? null;
            if (! $value instanceof Model) {
                continue;
            }

            if ($value->relationLoaded('branch') && $value->getRelation('branch') instanceof Branch) {
                return $value->getRelation('branch');
            }

            $branchId = $value->getAttribute('branch_id');
            if ($branchId) {
                return self::findBranchCached((int) $branchId);
            }

            if ($value->relationLoaded('employee') && $value->getRelation('employee') instanceof Model) {
                $emp = $value->getRelation('employee');
                if ($emp->relationLoaded('branch') && $emp->getRelation('branch') instanceof Branch) {
                    return $emp->getRelation('branch');
                }
                $empBranchId = $emp->getAttribute('branch_id');
                if ($empBranchId) {
                    return self::findBranchCached((int) $empBranchId);
                }
            }
        }

        return null;
    }

    private static function findBranchCached(int $branchId): ?Branch
    {
        if (! array_key_exists($branchId, self::$branchCache)) {
            self::$branchCache[$branchId] = Branch::withoutGlobalScopes()->find($branchId);
        }

        return self::$branchCache[$branchId];
    }

    public static function resolveLogoDataUri(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        if (str_starts_with($url, 'data:image/')) {
            return $url;
        }

        if (! preg_match('#^https?://#i', $url)) {
            return null;
        }

        $cacheKey = 'pdf_company_logo:'.sha1($url);

        try {
            $cached = Cache::get($cacheKey);
            if (is_string($cached)) {
                return $cached !== '' ? $cached : null;
            }

            $response = Http::timeout(3)
                ->withHeaders(['Accept' => 'image/*'])
                ->get($url);

            if (! $response->successful()) {
                Cache::put($cacheKey, '', 300);

                return null;
            }

            $body = $response->body();
            if ($body === '' || strlen($body) > 2 * 1024 * 1024) {
                Cache::put($cacheKey, '', 300);

                return null;
            }

            $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
            if (! str_starts_with($contentType, 'image/')) {
                Cache::put($cacheKey, '', 300);

                return null;
            }

            $dataUri = 'data:'.$contentType.';base64,'.base64_encode($body);
            Cache::put($cacheKey, $dataUri, 3600);

            return $dataUri;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
