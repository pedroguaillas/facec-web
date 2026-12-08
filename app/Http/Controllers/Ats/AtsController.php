<?php

namespace App\Http\Controllers\Ats;

use App\Http\Controllers\Controller;
use App\Services\Ats\AtsPeriod;
use App\Services\Ats\AtsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class AtsController extends Controller
{
    public function __construct(private AtsService $ats) {}

    /**
     * Descarga el ATS como `ATmmYYYY.xml`. `yearMonth` = "YYYY-MM"; con
     * `?type=semestral` cubre el semestre de ese mes (Mes 06 o 12).
     */
    public function download(Request $request, string $yearMonth): Response
    {
        $type = $request->validate([
            'type' => ['nullable', Rule::in(AtsPeriod::TYPES)],
        ])['type'] ?? AtsPeriod::MONTHLY;

        [$year, $month] = array_map('intval', explode('-', $yearMonth));
        abort_unless($month >= 1 && $month <= 12, 422, 'Mes inválido.');

        $company = Auth::user()->company;
        $branch = $company->branches()->orderBy('created_at')->first();
        $period = AtsPeriod::make($type, $year, $month);

        return response($this->ats->generate($company, $branch, $period), 200, [
            'Content-Type' => 'application/xml; charset=ISO-8859-1',
            'Content-Disposition' => "attachment; filename=\"{$period->filename()}\"",
        ]);
    }
}
