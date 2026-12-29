<?php

namespace Tchoblond59\LaraLight\Controllers;

use App\Http\Controllers\Controller;
use App\Plugin;
use App\Widget;
use Inertia\Inertia;
use Inertia\Response;
use Tchoblond59\LaraLight\LaraLightPlugin;
use Tchoblond59\LaraLight\UltiLightDiagnostic;
use Tchoblond59\LaraLight\UltiLightReport;

final class UltiLightController extends Controller
{
    public function __invoke(int $id): Response
    {
        $widget = Widget::with(['sensor', 'dashboard'])->findOrFail($id);
        $this->authorize('show', $widget->dashboard);
        abort_unless(Plugin::isEnabled(LaraLightPlugin::ID), 403);
        abort_unless($widget->sensor?->device_type === LaraLightPlugin::DIAGNOSTIC, 404);

        $device = new UltiLightDiagnostic($widget->sensor);
        $history = $device->errors()->simplePaginate(25)->through(static function ($row) {
            $report = UltiLightReport::parse($row->value);

            return [
                'id' => $row->id, 'date' => $row->created_at, 'value' => $row->value,
                'detail' => $report?->detail() ?? 'Format inconnu',
            ];
        });

        return Inertia::render('tchoblond59/laralight::Diagnostic', [
            'widget' => $widget->only('id', 'sensor_id', 'name', 'dashboard_id'),
            'diagnostic' => $device->state()->state,
            'ackMinutes' => fn () => $device->ackMinutes(),
            'history' => $history,
        ]);
    }
}
