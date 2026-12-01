<?php

namespace App\Http\Controllers;

use App\Models\Agenda;
use App\Support\AgendaScope;

class PublicAgendaController extends Controller
{
    public function index()
    {
        $query = Agenda::with(['room', 'unit'])
            ->whereDate('event_date', today());

        $host = request()->host();
        $serverHost = request()->server('HTTP_HOST');
        $scope = AgendaScope::fromHost($host);
        error_log("DEBUG host={$host} serverHost=" . var_export($serverHost, true) . " scope=" . var_export($scope, true) . " ext=" . var_export(config('agenda.external_domain'), true));
        if ($scope === AgendaScope::SCOPE_EXTERNAL) {
            $query->where('scope', AgendaScope::SCOPE_EXTERNAL);
        } elseif ($scope === AgendaScope::SCOPE_INTERNAL) {
            $query->where('scope', AgendaScope::SCOPE_INTERNAL);
        }

        $agendas = $query
            ->withCount([
                'employees as signed_count' => function ($query) {
                    $query->whereNotNull(
                        'agenda_employee.signature_image_path',
                    );
                },
            ])
            ->orderBy('event_time')
            ->get();

        return view('public.agenda-today', compact('agendas'));
    }
}