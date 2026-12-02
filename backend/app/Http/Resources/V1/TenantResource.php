<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TenantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                 => $this->id,
            'name'               => $this->name,
            'slug'               => $this->slug,
            // Contactos
            'email'              => $this->email,
            'phone'              => $this->phone,
            'website'            => $this->website,
            // Identificação fiscal (Angola)
            'tax_id'             => $this->tax_id,
            'inss_number'        => $this->inss_number,
            'legal_entity_type'  => $this->legal_entity_type,
            'economic_sector'    => $this->economic_sector,
            // Morada
            'logo_path'          => $this->logo_path,
            'address'            => $this->address,
            'city'               => $this->city,
            'province'           => $this->province,
            'country'            => $this->country,
            'postal_code'        => $this->postal_code,
            // Configurações
            'currency'           => $this->currency,
            'locale'             => $this->locale,
            'timezone'           => $this->timezone,
            'date_format'        => $this->date_format,
            'work_start_date'    => $this->work_start_date?->format('Y-m-d'),
            'closure_date'       => $this->closure_date?->format('Y-m-d'),
            'service_type'       => $this->service_type,
            'status'             => $this->status,
            'origin_type'        => $this->origin_type ?? 'platform',
            'created_by_tenant_id' => $this->created_by_tenant_id,
            'billing_email'      => $this->billing_email,
            'branding'           => $this->branding,
        ];
    }
}
