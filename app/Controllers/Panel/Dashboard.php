<?php

namespace App\Controllers\Panel;

use App\Libraries\TicketStats;

/**
 * Inicio: siempre el mes en curso (tickets creados del día 1 al último día
 * del mes). Los enlaces del dashboard abren el listado con el mismo rango,
 * así las cifras coinciden con los tickets que se ven.
 */
class Dashboard extends BasePanelController
{
    public function index()
    {
        [$from, $to] = TicketStats::currentMonthRange();

        $stats = (new TicketStats())->between($from, $to);

        return $this->render('dashboard', [
            'active'     => 'dashboard',
            'title'      => 'Inicio',
            'kpis'       => $stats->kpis(),
            'byCategory' => $stats->byCategory(true),
            'trend'      => $stats->weeklyTrend(8, true),
            'topPending' => $stats->topPending(5),
            'activity'   => $stats->recentActivity(8),
            'byPriority' => $stats->byPriority(),
            'from'       => $from,
            'to'         => $to,
        ]);
    }
}
