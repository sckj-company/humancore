<?php

namespace App\Http\Controllers\Api\V1\Setting;

use App\Http\Controllers\Api\V1\BaseController;
use App\Models\Setting;
use App\Services\Payroll\PayrollSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SettingController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Setting::class);

        $group = $request->string('group')->toString();

        $settings = Setting::query()
            ->when($group, fn ($q) => $q->where('group', $group))
            ->orderBy('group')
            ->orderBy('key')
            ->get()
            ->groupBy('group');

        return $this->success($settings);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'group' => ['required', 'string'],
            'key' => ['required', 'string'],
            'value' => ['required'],
        ])->validate();

        $setting = Setting::query()->where('group', $validated['group'])->first() ?? new Setting;
        $this->authorize('update', $setting);

        $setting = Setting::updateOrCreate(
            ['tenant_id' => tenant_id(), 'group' => $validated['group'], 'key' => $validated['key']],
            ['value' => $validated['value']],
        );

        return $this->success($setting, 'Configuração atualizada com sucesso.');
    }

    public function bulkUpdate(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'group' => ['required', 'string'],
            'values' => ['required', 'array'],
        ])->validate();

        $groupId = $validated['group'];
        $values = $validated['values'];

        $setting = Setting::query()->where('group', $groupId)->first() ?? new Setting;
        $this->authorize('update', $setting);

        $tid = tenant_id();
        $saved = [];

        foreach ($values as $key => $value) {
            $safeValue = $value ?? '';
            $setting = Setting::updateOrCreate(
                ['tenant_id' => $tid, 'group' => $groupId, 'key' => (string) $key],
                ['value' => $safeValue],
            );
            $saved[$key] = $setting->value;
        }

        $affectedPeriods = $groupId === 'payroll' && $tid
            ? app(PayrollSyncService::class)->markOpenPeriodsOutdatedForTenant(
                (int) $tid,
                'Configurações globais de remuneração/descontos atualizadas.',
            )
            : [];

        return $this->success([
            'group' => $groupId,
            'values' => $saved,
            'affected_periods' => $affectedPeriods,
        ], 'Configurações atualizadas com sucesso.');
    }
}
