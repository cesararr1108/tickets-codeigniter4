<?= $this->extend('panel/layout') ?>
<?= $this->section('content') ?>
<?php
/**
 * @var list<array> $rows
 * @var string|null $kind Filtro por tipo (desarrollo | proyecto)
 * @var string $responsable Filtro por programador ('' | 'none' | IdUser)
 * @var list<array> $agents
 */
use App\Libraries\DevelopmentBoard as Board;

$isAdmin = panel_is_admin();
$people  = Board::peopleAvailable();

// Opciones de los filtros: lo que realmente hay en la lista.
$months = array_values(array_unique(array_filter(array_column($rows, 'PlanMonth'))));
rsort($months);
$progs  = array_values(array_unique(array_map(static fn ($d) => (string) ($d['ProgrammerName'] ?? 'Sin asignar'), $rows)));
sort($progs);
?>
<a class="back-link" href="<?= site_url('panel/desarrollos') ?>"><?= icon('arrow-left') ?> Plan del mes</a>

<div class="page-head">
    <div>
        <h1><?= panel_is_admin() ? 'Desarrollos' : 'Mis desarrollos' ?></h1>
        <p class="muted">Todo lo que nació de un ticket de desarrollo o de proyecto, de todos los meses.</p>
    </div>
    <?php if (Board::projectsAvailable()): ?>
        <div class="month-nav">
            <a class="btn btn-sm <?= $kind === null ? 'btn-primary' : 'btn-outline' ?>" href="<?= site_url('panel/desarrollos/todos' . ($responsable !== '' ? '?responsable=' . rawurlencode($responsable) : '')) ?>">Todos</a>
            <?php foreach (Board::KINDS as $k => $label): ?>
                <a class="btn btn-sm <?= $kind === $k ? 'btn-primary' : 'btn-outline' ?>" href="<?= site_url('panel/desarrollos/todos?tipo=' . $k . ($responsable !== '' ? '&responsable=' . rawurlencode($responsable) : '')) ?>"><?= $label ?>s</a>
            <?php endforeach ?>
            <a class="btn btn-outline btn-sm" href="<?= site_url('panel/desarrollos/proyectos') ?>">Reporte de proyectos</a>
        </div>
    <?php endif ?>
</div>

<section class="card table-card">
    <?php if ($isAdmin): ?>
        <form method="get" class="period" data-autosubmit style="padding:16px 20px 0">
            <?php if ($kind !== null): ?><input type="hidden" name="tipo" value="<?= esc($kind, 'attr') ?>"><?php endif ?>
            <select name="responsable" class="select" aria-label="Filtrar por responsable">
                <option value="">Todos los responsables</option>
                <option value="none" <?= $responsable === 'none' ? 'selected' : '' ?>>Sin asignar</option>
                <?php foreach ($agents as $a): ?>
                    <option value="<?= esc($a['IdUser'], 'attr') ?>" <?= $responsable === (string) $a['IdUser'] ? 'selected' : '' ?>><?= esc($a['FullName']) ?></option>
                <?php endforeach ?>
            </select>
            <noscript><button class="btn btn-outline btn-sm">Filtrar</button></noscript>
        </form>
    <?php endif ?>
    <?php if ($rows !== []): ?>
        <div class="table-filter">
            <input type="search" class="input" id="dev-filter" data-table-filter="#dev-table" placeholder="Buscar en cualquier dato: código, ticket, compañía, asunto, programador, líder, mes, estado…" aria-label="Buscar">
            <select class="select" data-table-filter-col="#dev-table" data-key="estado" aria-label="Estado">
                <option value="">Todos los estados</option>
                <?php foreach (Board::STATES as $k => $label): ?><option value="<?= $k ?>"><?= esc($label) ?></option><?php endforeach ?>
            </select>
            <select class="select" data-table-filter-col="#dev-table" data-key="mes" aria-label="Mes">
                <option value="">Todos los meses</option>
                <?php foreach ($months as $m): ?><option value="<?= esc($m, 'attr') ?>"><?= esc(Board::monthName($m)) ?></option><?php endforeach ?>
            </select>
            <select class="select" data-table-filter-col="#dev-table" data-key="prioridad" aria-label="Prioridad">
                <option value="">Todas las prioridades</option>
                <?php foreach ($config->priorities as $k => $label): ?><option value="<?= esc($k, 'attr') ?>"><?= esc(is_array($label) ? ($label['label'] ?? $k) : $label) ?></option><?php endforeach ?>
            </select>
            <select class="select" data-table-filter-col="#dev-table" data-key="prog" aria-label="Programador">
                <option value="">Todos los programadores</option>
                <?php foreach ($progs as $n): ?><option value="<?= esc(mb_strtolower($n), 'attr') ?>"><?= esc($n) ?></option><?php endforeach ?>
            </select>
            <span class="muted small" data-table-count="#dev-table"></span>
        </div>
    <?php endif ?>
    <?php if ($rows === []): ?>
        <div class="empty-state">
            <?= icon('code', 'icon icon-xl') ?>
            <strong>Aún no hay desarrollos</strong>
            <span class="muted">Se crean al agregar un ticket de desarrollo al plan del mes.</span>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table" id="dev-table" data-sortable>
                <thead>
                    <tr>
                        <th>Desarrollo</th>
                        <th>Mes</th>
                        <th>Prioridad</th>
                        <th>Programador</th>
                        <?php if ($people): ?><th>Líder de proceso</th><th>Líder de proyecto</th><?php endif ?>
                        <th>Estado</th>
                        <th>Avance</th>
                        <th>Inconvenientes</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $d): ?>
                        <tr data-href="<?= site_url('panel/desarrollos/' . $d['IdDevelopment']) ?>"
                            data-estado="<?= esc($d['State'], 'attr') ?>" data-mes="<?= esc((string) $d['PlanMonth'], 'attr') ?>"
                            data-prioridad="<?= esc((string) $d['Priority'], 'attr') ?>" data-prog="<?= esc(mb_strtolower((string) ($d['ProgrammerName'] ?? 'Sin asignar')), 'attr') ?>"
                            data-search="<?= esc(implode(' ', [Board::STATES[$d['State']] ?? '', Board::KINDS[$d['Kind']] ?? '', Board::monthName($d['PlanMonth']), $d['RequesterEmail'] ?? '', $d['Companies'] ?? '', $d['Category'] ?? '', $d['Priority']]), 'attr') ?>">
                            <td class="cell-main">
                                <span class="mono muted small"><?= esc($d['Code']) ?> · <?= ticket_code($d['IdTicket']) ?> · Cía <?= esc($d['CodCompanies']) ?></span>
                                <span class="cell-title"><?= esc($d['Subject']) ?></span>
                                <?php if ($d['IsProject']): ?><div><?= dev_kind_chip($d) ?></div><?php endif ?>
                            </td>
                            <td><?= esc(Board::monthName($d['PlanMonth'])) ?></td>
                            <td><?= priority_badge($d['Priority']) ?></td>
                            <td><?= person_cell($d['AssignedUserId'] ?? null, $d['ProgrammerName'] ?? null) ?></td>
                            <?php if ($people): ?>
                                <td><?= person_cell($d['ProcessLeaderUserId'] ?? null, $d['ProcessLeaderName'] ?? null, '—') ?></td>
                                <td><?= person_cell($d['ProjectLeaderUserId'] ?? null, $d['ProjectLeaderName'] ?? null, '—') ?></td>
                            <?php endif ?>
                            <td><div><?= dev_state_badge($d) ?></div></td>
                            <td data-v="<?= (int) $d['Progress'] ?>"><?= dev_progress($d) ?></td>
                            <td>
                                <?php if ((int) $d['OpenIssues'] > 0): ?>
                                    <div><span class="chip chip-late"><?= (int) $d['OpenIssues'] ?> abierto<?= (int) $d['OpenIssues'] === 1 ? '' : 's' ?></span></div>
                                <?php else: ?>
                                    <span class="muted small">Ninguno</span>
                                <?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
