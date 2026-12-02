<?php
/**
 * Estadística por programador de un mes: cumplimiento de hitos, desarrollos
 * al 100 % y desarrollos aprobados. Las columnas se ordenan al hacer clic.
 *
 * @var list<array> $rows   Desarrollos del mes (withMonthGoal o closureItems)
 * @var string      $month
 * @var bool        $closed Mes cerrado (cifras guardadas)
 */
use App\Libraries\DevelopmentBoard as Board;

$people = Board::byProgrammer($rows);
$tot    = ['total' => 0, 'due' => 0, 'doneMs' => 0, 'full' => 0, 'approved' => 0];
foreach ($people as $p) {
    foreach ($tot as $k => $v) {
        $tot[$k] += $p[$k];
    }
}
$pct = static fn (int $a, int $b): int => $b > 0 ? (int) round($a / $b * 100) : 0;
?>
<section class="card table-card report-block" style="margin-top:20px">
    <div class="card-head" style="padding:20px 20px 0">
        <div>
            <h2>Cumplimiento por programador</h2>
            <p class="muted">
                Tres mediciones de <?= esc(Board::monthName($month)) ?>:
                <strong>hitos</strong> = tareas con fecha de cumplimiento en el mes que ya están terminadas;
                <strong>al 100 %</strong> = desarrollos con todas sus tareas terminadas;
                <strong>aprobados</strong> = desarrollos cuya entrega aprobó el administrador.
                Haz clic en un encabezado para ordenar.
            </p>
        </div>
    </div>
    <?php if ($people === []): ?>
        <p class="empty" style="padding:0 20px 20px">Sin desarrollos en el mes.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table" data-sortable>
                <thead>
                    <tr>
                        <th data-sort="text">Programador</th>
                        <th class="num" data-sort="num">Desarrollos</th>
                        <th class="num" data-sort="num" title="Hitos del mes terminados / hitos que vencen en el mes">Hitos cumplidos</th>
                        <th class="num" data-sort="num">% hitos</th>
                        <th class="num" data-sort="num" title="Desarrollos con todas las tareas terminadas">Al 100 %</th>
                        <th class="num" data-sort="num">% al 100 %</th>
                        <th class="num" data-sort="num" title="Entregas aprobadas por el administrador">Aprobados</th>
                        <th class="num" data-sort="num">% aprobados</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($people as $p): ?>
                        <tr>
                            <td data-v="<?= esc(mb_strtolower($p['name']), 'attr') ?>"><?= person_cell($p['id'], $p['name']) ?></td>
                            <td class="num" data-v="<?= $p['total'] ?>"><?= $p['total'] ?></td>
                            <td class="num" data-v="<?= $p['doneMs'] ?>"><?= $p['doneMs'] ?>/<?= $p['due'] ?></td>
                            <td class="num" data-v="<?= $p['due'] > 0 ? $p['milestonePct'] : -1 ?>"><?= $p['due'] > 0 ? $p['milestonePct'] . '%' : '—' ?></td>
                            <td class="num" data-v="<?= $p['full'] ?>"><?= $p['full'] ?>/<?= $p['total'] ?></td>
                            <td class="num" data-v="<?= $p['fullPct'] ?>"><?= $p['fullPct'] ?>%</td>
                            <td class="num" data-v="<?= $p['approved'] ?>"><?= $p['approved'] ?>/<?= $p['total'] ?></td>
                            <td class="num" data-v="<?= $p['approvedPct'] ?>"><?= $p['approvedPct'] ?>%</td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th>Total</th>
                        <th class="num"><?= $tot['total'] ?></th>
                        <th class="num"><?= $tot['doneMs'] ?>/<?= $tot['due'] ?></th>
                        <th class="num"><?= $tot['due'] > 0 ? $pct($tot['doneMs'], $tot['due']) . '%' : '—' ?></th>
                        <th class="num"><?= $tot['full'] ?>/<?= $tot['total'] ?></th>
                        <th class="num"><?= $pct($tot['full'], $tot['total']) ?>%</th>
                        <th class="num"><?= $tot['approved'] ?>/<?= $tot['total'] ?></th>
                        <th class="num"><?= $pct($tot['approved'], $tot['total']) ?>%</th>
                    </tr>
                </tfoot>
            </table>
        </div>
    <?php endif ?>
</section>
