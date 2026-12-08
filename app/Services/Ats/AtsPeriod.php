<?php

namespace App\Services\Ats;

use Illuminate\Support\Carbon;

/**
 * Periodo que cubre un ATS: un mes, o un semestre (RIMPE) que se reporta
 * con `Mes` = 06 (enero–junio) o 12 (julio–diciembre).
 */
final readonly class AtsPeriod
{
    const MONTHLY = 'mensual';

    const SEMIANNUAL = 'semestral';

    const TYPES = [self::MONTHLY, self::SEMIANNUAL];

    private function __construct(
        public int $year,
        public int $reportMonth,
        public Carbon $from,
        public Carbon $to,
        public bool $semiannual,
    ) {}

    /**
     * @param  int  $month  Para el semestral, cualquier mes del semestre (1–6 → primero, 7–12 → segundo)
     */
    public static function make(string $type, int $year, int $month): self
    {
        if ($type === self::SEMIANNUAL) {
            $reportMonth = $month <= 6 ? 6 : 12;
            $from = Carbon::create($year, $reportMonth - 5, 1)->startOfDay();

            return new self($year, $reportMonth, $from, $from->copy()->addMonths(5)->endOfMonth(), true);
        }

        $from = Carbon::create($year, $month, 1)->startOfDay();

        return new self($year, $month, $from, $from->copy()->endOfMonth(), false);
    }

    /**
     * Nombre de archivo que espera el DIMM: `ATmmYYYY.xml`.
     */
    public function filename(): string
    {
        return sprintf('AT%02d%04d.xml', $this->reportMonth, $this->year);
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function dateRange(): array
    {
        return [$this->from->toDateString(), $this->to->toDateString()];
    }
}
