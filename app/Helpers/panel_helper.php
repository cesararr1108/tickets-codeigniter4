<?php

use Config\Tickets;

if (! function_exists('tickets_config')) {
    function tickets_config(): Tickets
    {
        return config(Tickets::class);
    }
}

if (! function_exists('status_label')) {
    function status_label(?string $status): string
    {
        return tickets_config()->statuses[$status] ?? ucfirst((string) $status);
    }
}

if (! function_exists('priority_label')) {
    function priority_label(?string $priority): string
    {
        return tickets_config()->priorities[$priority] ?? ucfirst((string) $priority);
    }
}

if (! function_exists('status_badge')) {
    function status_badge(?string $status): string
    {
        return '<span class="badge badge-status badge-' . esc((string) $status, 'attr') . '">'
            . esc(status_label($status)) . '</span>';
    }
}

if (! function_exists('priority_badge')) {
    function priority_badge(?string $priority): string
    {
        return '<span class="badge badge-prio badge-' . esc((string) $priority, 'attr') . '">'
            . '<span class="dot"></span>' . esc(priority_label($priority)) . '</span>';
    }
}

if (! function_exists('ticket_code')) {
    function ticket_code(int|string $id): string
    {
        return 'TK-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    }
}

if (! function_exists('utc_to_local')) {
    /**
     * Convierte una fecha UTC de la BD a la zona horaria de visualización.
     */
    function utc_to_local(?string $utc): ?DateTimeImmutable
    {
        if ($utc === null || $utc === '') {
            return null;
        }

        try {
            $date = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        } catch (Exception) {
            return null;
        }

        return $date->setTimezone(new DateTimeZone(tickets_config()->displayTimezone));
    }
}

if (! function_exists('format_date')) {
    function format_date(?string $utc, string $format = 'd/m/Y H:i'): string
    {
        return utc_to_local($utc)?->format($format) ?? '—';
    }
}

if (! function_exists('time_ago')) {
    function time_ago(?string $utc): string
    {
        $date = utc_to_local($utc);

        if ($date === null) {
            return '—';
        }

        $seconds = time() - $date->getTimestamp();

        return match (true) {
            $seconds < 60     => 'hace un momento',
            $seconds < 3600   => 'hace ' . intdiv($seconds, 60) . ' min',
            $seconds < 86400  => 'hace ' . intdiv($seconds, 3600) . ' h',
            $seconds < 172800 => 'ayer',
            $seconds < 604800 => 'hace ' . intdiv($seconds, 86400) . ' días',
            default           => $date->format('d/m/Y'),
        };
    }
}

if (! function_exists('age_hours')) {
    function age_hours(?string $utc): float
    {
        $date = utc_to_local($utc);

        return $date ? max(0, (time() - $date->getTimestamp()) / 3600) : 0;
    }
}

if (! function_exists('target_state')) {
    /**
     * Estado de la meta de atención: ok | warn | late | done.
     */
    function target_state(array $ticket): string
    {
        if (($ticket['Status'] ?? '') === 'cerrado') {
            return 'done';
        }

        $target = tickets_config()->targetHours[$ticket['Priority'] ?? ''] ?? 72;
        $age    = age_hours($ticket['CreatedAt'] ?? null);

        return match (true) {
            $age >= $target        => 'late',
            $age >= $target * 0.75 => 'warn',
            default                => 'ok',
        };
    }
}

if (! function_exists('format_age')) {
    function format_age(?string $utc): string
    {
        $hours = age_hours($utc);

        return $hours < 24
            ? max(1, (int) round($hours)) . ' h'
            : (int) floor($hours / 24) . ' d';
    }
}

if (! function_exists('initials')) {
    function initials(?string $name): string
    {
        $words = preg_split('/\s+/u', trim((string) $name)) ?: [];
        $out   = '';

        foreach (array_slice(array_filter($words), 0, 2) as $word) {
            $out .= mb_strtoupper(mb_substr($word, 0, 1));
        }

        return $out !== '' ? $out : '?';
    }
}

if (! function_exists('chart_color')) {
    function chart_color(int $index): string
    {
        $palette = ['#2f6fdf', '#ea6a2f', '#1faa7a', '#e8a200', '#e5779f', '#5b4fcf', '#0e9fb3', '#d64545'];

        return $palette[$index % count($palette)];
    }
}

if (! function_exists('panel_user')) {
    function panel_user(): ?array
    {
        return session('panelUser');
    }
}

if (! function_exists('query_with')) {
    /**
     * URL actual con parámetros de query modificados.
     */
    function query_with(array $changes): string
    {
        $query = array_merge(service('request')->getGet() ?? [], $changes);
        $query = array_filter($query, static fn ($v) => $v !== null && $v !== '');

        return current_url() . ($query ? '?' . http_build_query($query) : '');
    }
}

if (! function_exists('icon')) {
    /**
     * Icono SVG en línea (trazo, 24x24).
     */
    function icon(string $name, string $class = 'icon'): string
    {
        static $paths = [
            'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
            'plus'      => '<path d="M12 5v14M5 12h14"/>',
            'list'      => '<path d="M9 6h11M9 12h11M9 18h11"/><circle cx="4.5" cy="6" r="1"/><circle cx="4.5" cy="12" r="1"/><circle cx="4.5" cy="18" r="1"/>',
            'user'      => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
            'inbox'     => '<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.5 5h13L22 12v6a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-6z"/>',
            'chart'     => '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
            'grid'      => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
            'search'    => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
            'moon'      => '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
            'sun'       => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
            'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
            'clock'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'check'     => '<path d="M20 6L9 17l-5-5"/>',
            'alert'     => '<path d="M12 3l10 18H2z"/><path d="M12 10v4M12 17.5v.5"/>',
            'flag'      => '<path d="M4 22V4M4 4h12l-2 4 2 4H4"/>',
            'send'      => '<path d="M22 2L11 13"/><path d="M22 2l-7 20-4-9-9-4z"/>',
            'trash'     => '<path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/>',
            'paperclip' => '<path d="M21 11.5l-8.5 8.5a5 5 0 0 1-7-7L14 4.5a3.3 3.3 0 0 1 4.7 4.7L10.2 17.7a1.7 1.7 0 0 1-2.4-2.4L15.5 7.6"/>',
            'arrow-left'=> '<path d="M19 12H5M11 18l-6-6 6-6"/>',
            'chat'      => '<path d="M21 15a4 4 0 0 1-4 4H8l-5 3V7a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4z"/>',
            'building'  => '<rect x="4" y="3" width="16" height="18" rx="1.5"/><path d="M9 7h1M14 7h1M9 11h1M14 11h1M9 15h1M14 15h1M10 21v-3h4v3"/>',
            'download'  => '<path d="M12 3v12M7 10l5 5 5-5"/><path d="M4 21h16"/>',
            'code'      => '<path d="M16 18l6-6-6-6M8 6l-6 6 6 6"/>',
            'cart'      => '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.7 12.4a1 1 0 0 0 1 .8h8.9a1 1 0 0 0 1-.8L20 7H6"/>',
            'lock'      => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
            'edit'      => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
            'tag'       => '<path d="M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8z"/><circle cx="7.5" cy="7.5" r="1.5"/>',
            'mail'      => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
            'filter'    => '<path d="M3 5h18l-7 8v6l-4 2v-8z"/>',
            'menu'      => '<path d="M3 6h18M3 12h18M3 18h18"/>',
            'x'         => '<path d="M18 6L6 18M6 6l12 12"/>',
            'trending'  => '<path d="M3 17l6-6 4 4 8-8"/><path d="M14 7h7v7"/>',
            'settings'  => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
            'bell'      => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/>',
            'users'     => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6.5 6.5 0 0 1 3.5 6"/>',
        ];

        return '<svg class="' . esc($class, 'attr') . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . ($paths[$name] ?? '') . '</svg>';
    }
}

if (! function_exists('panel_is_admin')) {
    /**
     * ¿El usuario es administrador? (Config\Tickets::$adminRoles)
     *
     * Mientras ningún usuario activo tenga un rol de administrador, todos
     * se consideran administradores (así no se pierde el acceso al instalar).
     */
    function panel_is_admin(): bool
    {
        $user = panel_user();

        if ($user === null) {
            return false;
        }

        $roles = array_map('mb_strtolower', tickets_config()->adminRoles);

        if ($roles === [] || in_array(mb_strtolower((string) ($user['role'] ?? '')), $roles, true)) {
            return true;
        }

        return ! panel_admins_exist();
    }
}

if (! function_exists('panel_admins_exist')) {
    /**
     * ¿Hay al menos un usuario activo con rol de administrador?
     */
    function panel_admins_exist(): bool
    {
        static $exists = null;

        if ($exists === null) {
            $roles = tickets_config()->adminRoles;

            $exists = $roles !== [] && db_connect()->table('Users u')
                ->join('Roles r', 'r.Id = u.RoleId')
                ->whereIn('r.Descripcion', $roles)
                ->where('u.IsActive', 1)
                ->countAllResults() > 0;
        }

        return $exists;
    }
}

if (! function_exists('panel_user_id')) {
    function panel_user_id(): ?string
    {
        $id = panel_user()['id'] ?? null;

        return $id === null ? null : (string) $id;
    }
}

if (! function_exists('format_duration')) {
    /**
     * Segundos -> "2 h 05 min" / "35 min" / "40 s".
     */
    function format_duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' s';
        }

        $minutes = intdiv($seconds, 60);

        if ($minutes < 60) {
            return $minutes . ' min';
        }

        return intdiv($minutes, 60) . ' h ' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) . ' min';
    }
}

if (! function_exists('dev_state_badge')) {
    /**
     * Estado de un desarrollo (App\Libraries\DevelopmentBoard::decorate()).
     */
    function dev_state_badge(array $dev): string
    {
        $state = (string) $dev['State'];

        return '<span class="dev-state dev-' . esc($state, 'attr') . '">' . esc(\App\Libraries\DevelopmentBoard::STATES[$state] ?? $state) . '</span>';
    }
}

if (! function_exists('dev_progress')) {
    /**
     * Barra de avance (horas terminadas / horas totales) con el porcentaje.
     */
    function dev_progress(array $dev): string
    {
        $pct   = (int) $dev['Progress'];
        $class = $dev['State'] === 'terminado' ? 'is-done' : ($dev['State'] === 'bloqueado' ? 'is-blocked' : '');

        return '<div class="dev-progress-row"><div class="dev-progress ' . $class . '"><span style="width: ' . $pct . '%"></span></div><b>' . $pct . '%</b></div>';
    }
}

if (! function_exists('dev_goal')) {
    /**
     * Meta del mes de un desarrollo (DevelopmentBoard::withMonthGoal()):
     * hitos cumplidos del mes y si cuenta para el cumplimiento.
     */
    function dev_goal(array $dev): string
    {
        if ($dev['GoalPct'] === null) {
            return '<span class="muted small">Sin hitos en el mes</span>';
        }

        $pct    = (int) $dev['GoalPct'];
        $detail = (int) $dev['MonthDue'] > 0
            ? (int) $dev['MonthDone'] . ' de ' . (int) $dev['MonthDue'] . ' hitos'
            : 'entrega (requerimiento)';
        $tag    = ! $dev['Eligible']
            ? '<span class="muted">sin asignar · no cuenta</span>'
            : ($dev['Met'] ? '<span class="dev-good">cumplido</span>' : '<span class="dev-warn">no cumplido</span>');

        return '<div class="dev-progress-row"><div class="dev-progress ' . ($dev['Met'] ? 'is-done' : '') . '"><span style="width: ' . $pct . '%"></span></div><b>' . $pct . '%</b></div>'
            . '<div class="small muted">' . esc($detail) . ' · ' . $tag . '</div>';
    }
}

if (! function_exists('dev_kind_chip')) {
    /**
     * Chip "Proyecto" (los desarrollos no llevan chip).
     */
    function dev_kind_chip(array $dev): string
    {
        return ! empty($dev['IsProject']) || ($dev['Kind'] ?? '') === 'proyecto'
            ? '<span class="chip chip-project">Proyecto</span>'
            : '';
    }
}

if (! function_exists('dev_health_badge')) {
    /**
     * Semáforo de un proyecto (App\Libraries\DevelopmentBoard::health()).
     */
    function dev_health_badge(array $dev): string
    {
        $h = (string) ($dev['Health'] ?? 'en_tiempo');

        return '<span class="dev-health health-' . esc($h, 'attr') . '">' . esc(\App\Libraries\DevelopmentBoard::HEALTH[$h] ?? $h) . '</span>';
    }
}


if (! function_exists('person_avatar')) {
    /**
     * Avatar de una persona: su foto si es usuario del panel y la subió; si no,
     * sus iniciales (también para quien solo tiene nombre escrito a mano).
     */
    function person_avatar(?string $userId, ?string $name, string $class = 'avatar-sm'): string
    {
        static $withPhoto = null;
        static $byName    = [];

        if ($withPhoto === null) {
            $withPhoto = [];

            if (\App\Models\UserModel::photoAvailable()) {
                foreach (db_connect()->table('Users')->select('IdUser, FullName')->where('PhotoPath IS NOT NULL', null, false)->get()->getResultArray() as $r) {
                    $withPhoto[(string) $r['IdUser']] = true;
                    $byName[mb_strtolower(trim((string) $r['FullName']))] = (string) $r['IdUser'];
                }
            }
        }

        $label = trim((string) $name);

        // Sin id (nombre guardado como texto): se busca el usuario por su nombre.
        if (($userId === null || $userId === '') && $label !== '') {
            $userId = $byName[mb_strtolower($label)] ?? null;
        }

        $inner = $userId !== null && $userId !== '' && isset($withPhoto[$userId])
            ? '<img src="' . esc(site_url('panel/foto/' . rawurlencode($userId)), 'attr') . '" alt="" width="28" height="28" loading="lazy">'
            : esc(initials($label));

        return '<span class="avatar ' . esc($class, 'attr') . '" title="' . esc($label, 'attr') . '">' . $inner . '</span>';
    }
}

if (! function_exists('person_cell')) {
    /**
     * Foto (o iniciales) y nombre de un responsable, para celdas de tablas.
     */
    function person_cell(?string $userId, ?string $name, string $empty = 'Sin asignar'): string
    {
        if (trim((string) $name) === '') {
            return '<span class="muted">' . esc($empty) . '</span>';
        }

        return '<span class="agent">' . person_avatar($userId, $name) . esc($name) . '</span>';
    }
}
