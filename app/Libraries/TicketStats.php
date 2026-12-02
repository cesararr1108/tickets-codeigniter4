<?php

namespace App\Libraries;

use App\Models\TicketTimeLogModel;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use Config\Tickets;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Indicadores y series para el dashboard y los reportes.
 *
 * Las agregaciones por fecha se hacen en PHP para no depender de
 * funciones de fecha propias de cada motor de BD.
 */
class TicketStats
{
    private BaseConnection $db;
    private Tickets $config;

    /** Rango de creación (UTC, [desde, hasta)) aplicado a todas las consultas. */
    private ?string $fromUtc = null;
    private ?string $toUtc   = null;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db     = $db ?? db_connect();
        $this->config = config(Tickets::class);
    }

    /**
     * Limita todas las consultas a los tickets creados entre dos fechas
     * locales "AAAA-MM-DD" (inclusive). null = sin límite por ese lado.
     */
    public function between(?string $from, ?string $to): static
    {
        [$this->fromUtc, $this->toUtc] = self::utcRange($from, $to);

        return $this;
    }

    /**
     * Fechas locales "AAAA-MM-DD" (inclusive) -> [desde, hasta) en UTC.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function utcRange(?string $from, ?string $to): array
    {
        $tz  = new DateTimeZone(config(Tickets::class)->displayTimezone);
        $utc = new DateTimeZone('UTC');

        return [
            $from === null ? null : (new DateTimeImmutable($from . ' 00:00:00', $tz))->setTimezone($utc)->format('Y-m-d H:i:s'),
            $to === null ? null : (new DateTimeImmutable($to . ' 00:00:00', $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Primer y último día del mes en curso (hora local del panel).
     *
     * @return array{0: string, 1: string}
     */
    public static function currentMonthRange(): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone(config(Tickets::class)->displayTimezone));

        return [$now->format('Y-m-01'), $now->format('Y-m-t')];
    }

    public function hasRange(): bool
    {
        return $this->fromUtc !== null || $this->toUtc !== null;
    }

    /**
     * Excluye las compras y aplica el rango de fechas. $alias = 't' o ''.
     */
    private function scope(BaseBuilder $builder, string $alias = '', bool $range = true): BaseBuilder
    {
        $p = $alias !== '' ? $alias . '.' : '';

        Purchases::exclude($builder, $alias);

        if ($range && $this->fromUtc !== null) {
            $builder->where($p . 'CreatedAt >=', $this->fromUtc);
        }

        if ($range && $this->toUtc !== null) {
            $builder->where($p . 'CreatedAt <', $this->toUtc);
        }

        return $builder;
    }

    /**
     * Límite inferior (UTC) para un periodo en días. null = todo.
     */
    public static function sinceUtc(?int $days): ?string
    {
        return $days ? gmdate('Y-m-d H:i:s', time() - $days * 86400) : null;
    }

    /**
     * Conteo por estado: ['abierto' => n, 'en_progreso' => n, 'cerrado' => n].
     *
     * @return array<string, int>
     */
    public function countByStatus(?string $sinceUtc = null): array
    {
        $builder = $this->db->table('Tickets')
            ->select('Status')
            ->selectCount('IdTicket', 'total')
            ->groupBy('Status');

        $this->scope($builder);

        if ($sinceUtc !== null) {
            $builder->where('CreatedAt >=', $sinceUtc);
        }

        $counts = array_fill_keys(array_keys($this->config->statuses), 0);

        foreach ($builder->get()->getResultArray() as $row) {
            $counts[$row['Status']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Indicadores principales del dashboard.
     *
     * @return array<string, int|float|null>
     */
    public function kpis(): array
    {
        $status  = $this->countByStatus();
        $pending = $status['abierto'] + $status['en_progreso'];

        $unassigned = $this->pendingBuilder()
            ->where('AssignedUserId', null)
            ->countAllResults();

        $highPending = $this->pendingBuilder()
            ->where('Priority', 'alta')
            ->countAllResults();

        $late = $this->countLate();

        // Con un rango de fechas, "creados" es el total del rango; si no, los últimos 30 días.
        $last30  = $this->hasRange() ? $status : $this->countByStatus(self::sinceUtc(30));
        $total30 = array_sum($last30);

        return [
            'pending'     => $pending,
            'open'        => $status['abierto'],
            'inProgress'  => $status['en_progreso'],
            'closed'      => $status['cerrado'],
            'unassigned'  => $unassigned,
            'highPending' => $highPending,
            'late'        => $late,
            'onTarget'    => $pending > 0 ? round(100 * ($pending - $late) / $pending) : null,
            'created30'   => $total30,
            'closed30'    => $last30['cerrado'],
            'closeRate30' => $total30 > 0 ? round(100 * $last30['cerrado'] / $total30) : null,
        ];
    }

    /**
     * Tickets abiertos o en progreso que superaron la meta de su prioridad.
     */
    public function countLate(?string $companyId = null): int
    {
        $total = 0;

        foreach ($this->config->targetHours as $priority => $hours) {
            $builder = $this->pendingBuilder()
                ->where('Priority', $priority)
                ->where('CreatedAt <', gmdate('Y-m-d H:i:s', time() - $hours * 3600));

            if ($companyId !== null) {
                $builder->where('CodCompanies', $companyId);
            }

            $total += $builder->countAllResults();
        }

        return $total;
    }

    private function pendingBuilder()
    {
        return $this->scope($this->db->table('Tickets'))
            ->whereIn('Status', ['abierto', 'en_progreso']);
    }

    /**
     * Tickets por categoría.
     *
     * @return list<array{id: int, name: string, total: int}>
     */
    public function byCategory(bool $onlyPending = true, ?string $sinceUtc = null): array
    {
        $builder = $this->db->table('Tickets t')
            ->select('t.IdCategory, cat.Category')
            ->selectCount('t.IdTicket', 'total')
            ->join('Category cat', 'cat.IdCategory = t.IdCategory', 'left')
            ->groupBy('t.IdCategory, cat.Category')
            ->orderBy('total', 'DESC');

        $this->scope($builder, 't');

        if ($onlyPending) {
            $builder->whereIn('t.Status', ['abierto', 'en_progreso']);
        }

        if ($sinceUtc !== null) {
            $builder->where('t.CreatedAt >=', $sinceUtc);
        }

        return array_map(static fn ($row) => [
            'id'    => (int) $row['IdCategory'],
            'name'  => $row['Category'] ?? 'Sin categoría',
            'total' => (int) $row['total'],
        ], $builder->get()->getResultArray());
    }

    /**
     * Tickets creados y cerrados por semana (últimas N semanas).
     * "Cerrados" se estima por la semana de creación de los tickets
     * que hoy están cerrados (la tabla no guarda fecha de cierre).
     *
     * @return list<array{label: string, created: int, closed: int}>
     */
    public function weeklyTrend(int $weeks = 8, bool $withinRange = false): array
    {
        $tz    = new DateTimeZone($this->config->displayTimezone);
        $today = new DateTimeImmutable('today', $tz);
        $start = $today->modify('monday this week')->modify('-' . ($weeks - 1) . ' weeks');
        $range = false;

        // Con el rango del dashboard (mes en curso): solo las semanas del mes y sus tickets.
        if ($withinRange && $this->hasRange() && $this->fromUtc !== null && $this->toUtc !== null) {
            $first = (new DateTimeImmutable($this->fromUtc, new DateTimeZone('UTC')))->setTimezone($tz);
            $last  = (new DateTimeImmutable($this->toUtc, new DateTimeZone('UTC')))->setTimezone($tz)->modify('-1 day');
            $start = $first->modify('monday this week')->setTime(0, 0);
            $weeks = (int) floor($start->diff($last->setTime(0, 0))->days / 7) + 1;
            $range = true;
        }

        $series = [];

        for ($i = 0; $i < $weeks; $i++) {
            $week = $start->modify("+{$i} weeks");

            $series[$week->format('Y-m-d')] = [
                'label'   => $week->format('d/m'),
                'created' => 0,
                'closed'  => 0,
            ];
        }

        $rows = $this->scope($this->db->table('Tickets'), '', $range)
            ->select('CreatedAt, Status')
            ->where('CreatedAt >=', $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'))
            ->get()
            ->getResultArray();

        foreach ($rows as $row) {
            $local = (new DateTimeImmutable($row['CreatedAt'], new DateTimeZone('UTC')))->setTimezone($tz);
            $key   = $local->modify('monday this week')->format('Y-m-d');

            if (! isset($series[$key])) {
                continue;
            }

            $series[$key]['created']++;

            if ($row['Status'] === 'cerrado') {
                $series[$key]['closed']++;
            }
        }

        return array_values($series);
    }

    /**
     * Pendientes más urgentes: prioridad alta primero y luego los más antiguos.
     */
    public function topPending(int $limit = 5): array
    {
        $repo    = new TicketRepository($this->db);
        $builder = $this->scope($repo->builder(), 't')->whereIn('t.Status', ['abierto', 'en_progreso']);

        $repo->applySort($builder, 'prioridad');

        return $builder->limit($limit)->get()->getResultArray();
    }

    /**
     * Últimos movimientos: tickets creados y mensajes del chat.
     *
     * @return list<array<string, mixed>>
     */
    public function recentActivity(int $limit = 8): array
    {
        $tickets = $this->scope($this->db->table('Tickets'), '', false)
            ->select('IdTicket, Subject, Status, Priority, RequesterEmail, CreatedAt')
            ->orderBy('CreatedAt', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        $messages = Purchases::exclude($this->db->table('TicketMessages m')
            ->select('m.MessageId, m.IdTicket, m.SenderType, m.SenderName, m.Message, m.CreatedAt, t.Subject')
            ->join('Tickets t', 't.IdTicket = m.IdTicket', 'left'), 't')
            ->orderBy('m.CreatedAt', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        $items = [];

        foreach ($tickets as $ticket) {
            $items[] = ['type' => 'ticket'] + $ticket;
        }

        foreach ($messages as $message) {
            $items[] = ['type' => 'message'] + $message;
        }

        usort($items, static fn ($a, $b) => strcmp((string) $b['CreatedAt'], (string) $a['CreatedAt']));

        return array_slice($items, 0, $limit);
    }

    /**
     * Conteo por estado agrupado por una columna (compañía, agente, etc.).
     *
     * @return list<array<string, mixed>>
     */
    public function statusMatrix(string $groupColumn, string $nameColumn, string $joinTable, string $joinOn, ?string $sinceUtc = null): array
    {
        $builder = $this->db->table('Tickets t')
            ->select("{$groupColumn} AS groupId, {$nameColumn} AS groupName, t.Status")
            ->selectCount('t.IdTicket', 'total')
            ->join($joinTable, $joinOn, 'left')
            ->groupBy("{$groupColumn}, {$nameColumn}, t.Status");

        $this->scope($builder, 't');

        if ($sinceUtc !== null) {
            $builder->where('t.CreatedAt >=', $sinceUtc);
        }

        $groups = [];

        foreach ($builder->get()->getResultArray() as $row) {
            $key = (string) ($row['groupId'] ?? '');

            $groups[$key] ??= [
                'id'          => $row['groupId'],
                'name'        => $row['groupName'],
                'abierto'     => 0,
                'en_progreso' => 0,
                'cerrado'     => 0,
                'total'       => 0,
            ];

            $groups[$key][$row['Status']] = (int) $row['total'];
            $groups[$key]['total'] += (int) $row['total'];
        }

        usort($groups, static fn ($a, $b) => $b['total'] <=> $a['total']);

        return $groups;
    }

    /**
     * Tickets por estado agrupados por el área del solicitante (respuesta
     * "Área" del formulario del widget; tickets sin ese dato van a "Sin dato").
     * Se agrupa en PHP porque TicketFormAnswers.Value es nvarchar(max).
     *
     * @return list<array<string, mixed>>
     */
    public function areaMatrix(?string $sinceUtc = null): array
    {
        $builder = $this->db->table('Tickets t')
            ->select('t.IdTicket, t.Status, fa.Value AS AreaName')
            ->join('TicketFormAnswers fa', "fa.IdTicket = t.IdTicket AND fa.FieldKey IN ('area', 'area_solicitante')", 'left');

        $this->scope($builder, 't');

        if ($sinceUtc !== null) {
            $builder->where('t.CreatedAt >=', $sinceUtc);
        }

        $groups = [];
        $seen   = [];

        foreach ($builder->get()->getResultArray() as $row) {
            // Un ticket cuenta una sola vez aunque tenga más de una respuesta de área.
            if (isset($seen[$row['IdTicket']])) {
                continue;
            }

            $seen[$row['IdTicket']] = true;

            $name = trim((string) ($row['AreaName'] ?? ''));
            $key  = mb_strtolower($name);

            $groups[$key] ??= [
                'id'          => $name === '' ? null : $name,
                'name'        => $name,
                'abierto'     => 0,
                'en_progreso' => 0,
                'cerrado'     => 0,
                'total'       => 0,
            ];

            $groups[$key][$row['Status']]++;
            $groups[$key]['total']++;
        }

        usort($groups, static fn ($a, $b) => $b['total'] <=> $a['total']);

        return $groups;
    }

    /**
     * Tiempo de trabajo (cronómetro) por usuario en el periodo.
     * Una sesión cuenta en el periodo en que se inició.
     * $formKey limita a un tipo de ticket (TicketFormAnswers.FormKey:
     * 'incidente', 'requerimiento'...); null = todos.
     *
     * @return list<array{id: string, name: string, tickets: int, closed: int, sessions: int, seconds: int, average: int}>
     */
    public function timeByUser(?string $sinceUtc = null, ?string $formKey = null): array
    {
        if (! TicketTimeLogModel::available() || ($formKey !== null && ! $this->db->tableExists('TicketFormAnswers'))) {
            return [];
        }

        $builder = $this->db->table('TicketTimeLogs l')
            ->select('l.IdTicket, l.IdUser, l.StartedAt, l.EndedAt, t.Status, t.AssignedUserId, u.FullName')
            ->join('Tickets t', 't.IdTicket = l.IdTicket', 'left')
            ->join('Users u', 'u.IdUser = l.IdUser', 'left');

        Purchases::exclude($builder, 't');

        if ($sinceUtc !== null) {
            $builder->where('l.StartedAt >=', $sinceUtc);
        }

        if ($this->fromUtc !== null) {
            $builder->where('l.StartedAt >=', $this->fromUtc);
        }

        if ($this->toUtc !== null) {
            $builder->where('l.StartedAt <', $this->toUtc);
        }

        if ($formKey !== null) {
            $builder->where('(SELECT MIN(fa.FormKey) FROM TicketFormAnswers fa WHERE fa.IdTicket = l.IdTicket) = ' . $this->db->escape($formKey), null, false);
        }

        $users = [];
        $now   = time();

        foreach ($builder->get()->getResultArray() as $row) {
            $id = (string) $row['IdUser'];

            $users[$id] ??= [
                'id'       => $id,
                'name'     => $row['FullName'] ?? $id,
                'tickets'  => [],
                'sessions' => 0,
                'seconds'  => 0,
            ];

            $users[$id]['sessions']++;
            $users[$id]['seconds'] += TicketTimeLogModel::duration($row, $now);
            $users[$id]['tickets'][$row['IdTicket']] = $row['Status'] === 'cerrado';
        }

        $result = [];

        foreach ($users as $u) {
            $count    = count($u['tickets']);
            $result[] = [
                'id'       => $u['id'],
                'name'     => $u['name'],
                'tickets'  => $count,
                'closed'   => count(array_filter($u['tickets'])),
                'sessions' => $u['sessions'],
                'seconds'  => $u['seconds'],
                'average'  => $count > 0 ? intdiv($u['seconds'], $count) : 0,
            ];
        }

        usort($result, static fn ($a, $b) => $b['seconds'] <=> $a['seconds']);

        return $result;
    }

    /**
     * @return array<string, int>
     */
    public function byPriority(?string $sinceUtc = null): array
    {
        $builder = $this->db->table('Tickets')
            ->select('Priority')
            ->selectCount('IdTicket', 'total')
            ->groupBy('Priority');

        $this->scope($builder);

        if ($sinceUtc !== null) {
            $builder->where('CreatedAt >=', $sinceUtc);
        }

        $counts = array_fill_keys(array_keys($this->config->priorities), 0);

        foreach ($builder->get()->getResultArray() as $row) {
            $counts[$row['Priority']] = (int) $row['total'];
        }

        return $counts;
    }
}
