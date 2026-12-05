<?php

namespace App\Controllers\Panel;

use App\Libraries\AttachmentStore;
use App\Libraries\CategoryCompanies;
use App\Libraries\DevelopmentBoard;
use App\Libraries\Purchases;
use App\Libraries\TicketRepository;
use App\Models\TicketChangeModel;
use App\Models\TicketEscalationModel;
use App\Models\TicketFormAnswerModel;
use App\Libraries\TicketNotifier;
use App\Models\TicketMessageModel;
use App\Models\TicketModel;
use App\Models\TicketTimeLogModel;

class Tickets extends BasePanelController
{
    /** Mensaje cuando se intenta modificar un ticket cerrado. */
    private const CLOSED_MESSAGE = 'El ticket está cerrado y no se puede modificar.';

    private const FILTER_KEYS = ['q', 'status', 'priority', 'company', 'branch', 'category', 'subcategory', 'assigned', 'escalated', 'desde', 'hasta', 'sort', 'dir'];

    /**
     * GET /panel/tickets
     */
    public function index()
    {
        $filters = [];

        foreach (self::FILTER_KEYS as $key) {
            $filters[$key] = trim((string) ($this->request->getGet($key) ?? ''));
        }

        $page    = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = $this->config->perPage;
        $result  = (new TicketRepository())->paginate($filters, $page, $perPage, $this->user['id'] ?? null);

        $active = match (true) {
            $filters['escalated'] === '1'   => 'escalated',
            $filters['assigned'] === 'me'   => 'mine',
            $filters['assigned'] === 'none' => 'unassigned',
            default                         => 'tickets',
        };

        return $this->render('tickets/index', [
            'active'  => $active,
            'title'   => match ($active) {
                'escalated'  => 'Tickets escalados',
                'mine'       => 'Mis tickets asignados',
                'unassigned' => 'Tickets sin asignar',
                default      => 'Tickets',
            },
            'filters' => $filters,
            'tickets' => $result['rows'],
            'total'   => $result['total'],
            'page'    => $page,
            'pages'   => max(1, (int) ceil($result['total'] / $perPage)),
            'lookups' => $this->lookups(),
        ]);
    }

    /**
     * GET /panel/tickets/exportar
     * Exporta a Excel (CSV UTF-8 con BOM, separador ;) todos los tickets que
     * cumplen los filtros del listado, sin paginar.
     */
    public function export()
    {
        $filters = [];

        foreach (self::FILTER_KEYS as $key) {
            $filters[$key] = trim((string) ($this->request->getGet($key) ?? ''));
        }

        $repo    = new TicketRepository();
        $builder = $repo->applyFilters($repo->builder(), $filters, $this->user['id'] ?? null);
        $repo->applySort($builder, $filters['sort'], $filters['dir']);
        $rows = $builder->get()->getResultArray();

        $config = $this->config;
        $out    = fopen('php://temp', 'w+b');
        $put    = static fn (array $line) => fputcsv($out, array_map(
            // Evita inyección de fórmulas al abrir en Excel.
            static fn ($v) => is_string($v) && $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'" . $v : $v,
            $line
        ), ';', '"', '');

        $put(['Ticket', 'Fecha', 'Asunto', 'Solicitante', 'Compañía', 'Sucursal', 'Categoría', 'Subcategoría', 'Prioridad', 'Estado', 'Escalado', 'Agente']);

        foreach ($rows as $t) {
            $put([
                ticket_code($t['IdTicket']),
                // AAAA-MM-DD HH:MM: Excel lo reconoce como fecha en cualquier idioma.
                format_date($t['CreatedAt'], 'Y-m-d H:i'),
                $t['Subject'],
                $t['RequesterEmail'],
                $t['Companies'] ?? $t['CodCompanies'],
                $t['Branches'] ?? $t['CodBranches'],
                $t['Category'] ?? '',
                $t['SubCategory'] ?? '',
                $config->priorities[$t['Priority']] ?? $t['Priority'],
                $config->statuses[$t['Status']] ?? $t['Status'],
                ! empty($t['Escalated']) ? 'Sí' : 'No',
                $t['AssignedName'] ?? 'Sin asignar',
            ]);
        }

        rewind($out);
        $csv = "\xEF\xBB\xBF" . stream_get_contents($out);
        fclose($out);

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->setHeader('Content-Disposition', 'attachment; filename="tickets-' . date('Y-m-d') . '.csv"')
            ->setBody($csv);
    }

    /**
     * GET /panel/tickets/{id}
     */
    public function show(int $id)
    {
        $ticket = (new TicketRepository())->find($id);

        if ($ticket === null) {
            return redirect()->to(site_url('panel/tickets'))->with('error', 'El ticket no existe.');
        }

        $db = db_connect();

        $me         = panel_user_id();
        $isAdmin    = panel_is_admin();
        $isAssignee = $ticket['AssignedUserId'] !== null && (string) $ticket['AssignedUserId'] === $me;
        $isOpen     = $ticket['Status'] !== 'cerrado';
        $escalation = model(TicketEscalationModel::class);
        $timer      = TicketTimeLogModel::available() ? model(TicketTimeLogModel::class) : null;

        return $this->render('tickets/show', [
            'active'      => 'tickets',
            'title'       => ticket_code($id),
            'ticket'      => $ticket,
            // Un ticket cerrado queda en solo lectura (el administrador puede reabrirlo).
            'perm'        => [
                'isAdmin'  => $isAdmin,
                'isOpen'   => $isOpen,
                // Solo el responsable conversa con el solicitante.
                'canChat'  => $isOpen && $isAssignee,
                // Estado/prioridad: el administrador o el responsable.
                'canManage' => $isOpen && ($isAdmin || $isAssignee),
                // Compañía, sucursal, categoría, asunto…: el administrador o el responsable.
                'canEditData' => $isOpen && ($isAdmin || $isAssignee),
                // Un técnico solo puede tomar tickets sin responsable.
                'canTake'  => $isOpen && ! $isAssignee && ($isAdmin || $ticket['AssignedUserId'] === null),
                'canAssign'   => $isOpen && $isAdmin,
                'canEscalate' => $isOpen && $isAssignee && TicketEscalationModel::available(),
                'canReopen'   => ! $isOpen && $isAdmin,
                // Cancelar / rechazar: el administrador o el responsable. Eliminar: solo el administrador.
                'canDismiss'  => $isOpen && ($isAdmin || $isAssignee),
                'canDelete'   => $isAdmin,
                'isAssignee'  => $isAssignee,
            ],
            'changes'     => $changes = model(TicketChangeModel::class)->forTicket($id),
            'outcome'     => $isOpen ? null : $this->outcomeFrom($changes),
            'development' => (new DevelopmentBoard())->findByTicket($id),
            // Compras creadas desde este ticket (o, si es una compra, su ticket original).
            'purchases'   => Purchases::forTicket($id),
            'parentTicket' => ! empty($ticket['ParentTicketId']) ? (new TicketRepository())->find((int) $ticket['ParentTicketId']) : null,
            'canPurchase' => $isOpen && ($isAdmin || $isAssignee) && Purchases::canCreateFrom($ticket),
            'timer'       => $timer === null ? null : [
                'running' => $timer->runningFor($id),
                'total'   => $timer->totalSeconds($id),
            ],
            'escalation'  => $escalation->activeFor($id),
            'escalations' => $escalation->historyFor($id),
            'messages'    => model(TicketMessageModel::class)->forTicket($id),
            'formAnswers' => $this->formAnswers($id),
            'attachments' => $db->table('TicketAttachments')->where('TicketId', $id)->orderBy('CreatedAt')->get()->getResultArray(),
            'history'     => $db->table('Tickets')
                ->select('IdTicket, Subject, Status, CreatedAt')
                ->where('RequesterEmail', $ticket['RequesterEmail'])
                ->where('IdTicket !=', $id)
                ->orderBy('CreatedAt', 'DESC')
                ->limit(5)
                ->get()
                ->getResultArray(),
            'lookups'     => $this->lookups(),
        ]);
    }

    /**
     * POST /panel/tickets/{id}
     * Cambia estado, prioridad o agente asignado.
     */
    public function update(int $id)
    {
        $model  = model(TicketModel::class);
        $ticket = $model->find($id);

        if ($ticket === null) {
            return redirect()->to(site_url('panel/tickets'))->with('error', 'El ticket no existe.');
        }

        if ($ticket['Status'] === 'cerrado') {
            return redirect()->to(site_url("panel/tickets/{$id}"))->with('error', self::CLOSED_MESSAGE);
        }

        $me         = panel_user_id();
        $isAdmin    = panel_is_admin();
        $current    = $ticket['AssignedUserId'] === null ? '' : (string) $ticket['AssignedUserId'];
        $isAssignee = $current !== '' && $current === $me;

        // Técnico: solo gestiona tickets propios o sin responsable, y solo se asigna a sí mismo.
        if (! $isAdmin) {
            $assignedPost = $this->request->getPost('AssignedUserId');
            $assignedPost = $assignedPost === null ? $current : trim((string) $assignedPost);

            if ($current !== '' && ! $isAssignee) {
                return redirect()->back()->with('error', 'Este ticket lo atiende otra persona. Solo el administrador puede reasignarlo.');
            }

            if ($assignedPost !== '' && $assignedPost !== $me) {
                return redirect()->back()->with('error', 'Solo puedes asignarte el ticket a ti mismo.');
            }

            if ($assignedPost === '' && ! $isAssignee) {
                return redirect()->back()->with('error', 'Primero toma el ticket para gestionarlo.');
            }
        }

        $data = [];

        $status = $this->request->getPost('Status');
        if (is_string($status) && isset($this->config->statuses[$status])) {
            $data['Status'] = $status;
        }

        $priority = $this->request->getPost('Priority');
        if (is_string($priority) && isset($this->config->priorities[$priority])) {
            $data['Priority'] = $priority;
        }

        $assigned = $this->request->getPost('AssignedUserId');
        if ($assigned !== null) {
            $assigned = trim((string) $assigned);
            $exists   = $assigned === '' || db_connect()->table('Users')->where('IdUser', $assigned)->countAllResults() > 0;

            if (! $exists) {
                return redirect()->back()->with('error', 'El agente seleccionado no existe.');
            }

            $data['AssignedUserId'] = $assigned === '' ? null : $assigned;
        }

        $files = AttachmentStore::uploaded('files');
        $note  = mb_substr(trim((string) $this->request->getPost('CloseNote')), 0, 2000);

        if ($data === [] && $files === []) {
            return redirect()->back();
        }

        $closing = ($data['Status'] ?? '') === 'cerrado';

        // La evidencia solo se adjunta al cerrar; se valida antes de tocar el ticket.
        if (! $closing) {
            $files = [];
            $note  = '';
        }

        foreach ($files as $file) {
            if ($error = AttachmentStore::error($file)) {
                return redirect()->back()->with('error', $error);
            }
        }

        // Solo se validan los campos que cambian.
        if ($data !== []) {
            $model->skipValidation(true)->update($id, $data);
            model(TicketChangeModel::class)->record($id, $ticket, $data, $this->user);
        }

        // Comentario opcional de cierre: queda en la conversación con el solicitante.
        if ($closing && $note !== '') {
            model(TicketMessageModel::class)->insert([
                'IdTicket'   => $id,
                'SenderType' => 'agente',
                'SenderName' => $this->user['name'],
                'Message'    => $note,
            ]);
        }

        // El cronómetro se detiene al cerrar o al cambiar de responsable.
        $reassigned = array_key_exists('AssignedUserId', $data) && (string) ($data['AssignedUserId'] ?? '') !== $current;

        if (($closing || $reassigned) && TicketTimeLogModel::available()) {
            model(TicketTimeLogModel::class)->stop($id);
        }

        try {
            foreach ($files as $file) {
                AttachmentStore::store($id, $file);
            }
        } catch (\Throwable $e) {
            log_message('error', '[Panel] Adjuntos de cierre: ' . $e->getMessage());

            return redirect()->to(site_url("panel/tickets/{$id}"))->with('error', 'El ticket se actualizó, pero no se pudieron guardar los adjuntos.');
        }

        $this->notifyRequester($ticket, $data);

        return redirect()->to(site_url("panel/tickets/{$id}"))->with('success', $files === [] ? 'Ticket actualizado.' : 'Ticket actualizado y evidencia adjuntada.');
    }

    /**
     * GET /panel/tickets/{id}/messages?after={MessageId}
     * Mensajes nuevos para refrescar el chat (JSON).
     */
    public function messages(int $id)
    {
        $after = (int) ($this->request->getGet('after') ?? 0);

        $rows = model(TicketMessageModel::class)
            ->where('IdTicket', $id)
            ->where('MessageId >', $after)
            ->orderBy('MessageId', 'ASC')
            ->findAll();

        return $this->response->setJSON([
            'messages' => array_map(fn ($m) => $this->messagePayload($m), $rows),
        ]);
    }

    /**
     * POST /panel/tickets/{id}/messages
     * Respuesta del agente en el chat.
     */
    public function addMessage(int $id)
    {
        $isAjax  = $this->request->isAJAX();
        $message = trim((string) $this->request->getPost('Message'));

        $ticket = model(TicketModel::class)->find($id);

        if ($ticket !== null && $ticket['Status'] === 'cerrado') {
            return $isAjax
                ? $this->response->setStatusCode(409)->setJSON(['message' => self::CLOSED_MESSAGE, 'csrf' => csrf_hash()])
                : redirect()->back()->with('error', self::CLOSED_MESSAGE);
        }

        if ($ticket !== null && (string) ($ticket['AssignedUserId'] ?? '') !== panel_user_id()) {
            $error = 'Solo el responsable del ticket puede conversar con el solicitante. Toma el ticket primero.';

            return $isAjax
                ? $this->response->setStatusCode(403)->setJSON(['message' => $error, 'csrf' => csrf_hash()])
                : redirect()->back()->with('error', $error);
        }

        // Adjuntos de la respuesta (el solicitante los ve en su ticket).
        $files = AttachmentStore::uploaded('files');

        foreach ($files as $file) {
            if ($error = AttachmentStore::error($file)) {
                return $isAjax
                    ? $this->response->setStatusCode(422)->setJSON(['message' => $error, 'csrf' => csrf_hash()])
                    : redirect()->back()->with('error', $error);
            }
        }

        if ($ticket === null || ($message === '' && $files === [])) {
            $error = $ticket === null ? 'El ticket no existe.' : 'Escribe un mensaje.';

            return $isAjax
                ? $this->response->setStatusCode(422)->setJSON(['message' => $error, 'csrf' => csrf_hash()])
                : redirect()->back()->with('error', $error);
        }

        try {
            foreach ($files as $file) {
                AttachmentStore::store($id, $file);
            }
        } catch (\Throwable $e) {
            log_message('error', '[Panel] Adjuntos de la respuesta: ' . $e->getMessage());

            $error = 'No se pudieron guardar los adjuntos.';

            return $isAjax
                ? $this->response->setStatusCode(500)->setJSON(['message' => $error, 'csrf' => csrf_hash()])
                : redirect()->back()->with('error', $error);
        }

        // La conversación deja constancia de qué archivos se enviaron.
        if ($files !== []) {
            $names   = implode(', ', array_map(static fn ($f) => $f->getClientName(), $files));
            $message = trim($message . "\n\n📎 Adjuntos: " . $names);
        }

        $model = model(TicketMessageModel::class);

        $model->insert([
            'IdTicket'   => $id,
            'SenderType' => 'agente',
            'SenderName' => $this->user['name'],
            'Message'    => $message,
        ]);

        $row = $model->find($model->getInsertID());

        (new TicketNotifier())->chatFromAgent($ticket, $message, (string) $this->user['name']);

        if (! $isAjax) {
            return redirect()->to(site_url("panel/tickets/{$id}") . '#chat');
        }

        return $this->response->setJSON([
            'message' => $row ? $this->messagePayload($row) : null,
            'csrf'    => csrf_hash(),
        ]);
    }

    /**
     * GET /panel/tickets/nuevo
     */
    public function create()
    {
        return $this->render('tickets/create', [
            'active'  => 'new',
            'title'   => 'Nueva solicitud',
            'lookups' => $this->lookups(),
            'errors'  => session()->getFlashdata('errors') ?? [],
        ]);
    }

    /**
     * POST /panel/tickets
     */
    public function store()
    {
        $post = $this->request->getPost();

        $data = [
            'CodCompanies'   => trim((string) ($post['CodCompanies'] ?? '')),
            'CodBranches'    => trim((string) ($post['CodBranches'] ?? '')),
            'RequesterEmail' => trim((string) ($post['RequesterEmail'] ?? '')),
            'Subject'        => trim((string) ($post['Subject'] ?? '')),
            'IdCategory'     => (int) ($post['IdCategory'] ?? 0) ?: '',
            'Priority'       => (string) ($post['Priority'] ?? ''),
            'Status'         => 'abierto',
        ];

        if (! empty($post['IdSubCategory'])) {
            $data['IdSubCategory'] = (int) $post['IdSubCategory'];
        }

        if (! empty($post['AssignedUserId'])) {
            if (! panel_is_admin() && (string) $post['AssignedUserId'] !== panel_user_id()) {
                return redirect()->back()->withInput()->with('errors', ['AssignedUserId' => 'Solo puedes asignarte el ticket a ti mismo.']);
            }

            $data['AssignedUserId'] = (string) $post['AssignedUserId'];
        }

        $description = trim((string) ($post['Description'] ?? ''));
        $model       = model(TicketModel::class);

        $branchOk = db_connect()->table('Branches')
            ->where('CodBranches', $data['CodBranches'])
            ->where('CodCompanies', $data['CodCompanies'])
            ->countAllResults() > 0;

        if (! $branchOk) {
            return redirect()->back()->withInput()->with('errors', ['CodBranches' => 'La sucursal no pertenece a la compañía seleccionada.']);
        }

        if ($error = $this->categoryError($data['CodCompanies'], (int) $data['IdCategory'], $data['IdSubCategory'] ?? null)) {
            return redirect()->back()->withInput()->with('errors', $error);
        }

        if (! $model->insert($data)) {
            return redirect()->back()->withInput()->with('errors', $model->errors());
        }

        $id = (int) $model->getInsertID();

        if ($description !== '') {
            model(TicketMessageModel::class)->insert([
                'IdTicket'   => $id,
                'SenderType' => 'cliente',
                'SenderName' => $data['RequesterEmail'],
                'Message'    => $description,
            ]);
        }

        if ($created = $model->find($id)) {
            (new TicketNotifier())->ticketCreated($created, panel_user_id());
        }

        return redirect()->to(site_url("panel/tickets/{$id}"))
            ->with('success', 'Ticket ' . ticket_code($id) . ' creado.');
    }

    /**
     * POST /panel/tickets/{id}/compra
     * Crea un ticket de compra (diadema, mouse, etc.) a partir del ticket
     * original. Queda en la pestaña "Compras" y no cuenta en reportes.
     */
    public function createPurchase(int $id)
    {
        $model  = model(TicketModel::class);
        $ticket = $model->find($id);

        if ($ticket === null) {
            return redirect()->to(site_url('panel/tickets'))->with('error', 'El ticket no existe.');
        }

        if (! Purchases::available()) {
            return redirect()->back()->with('error', 'Falta ejecutar app/Database/sql/OrdenDesarrollosYCompras.sql para usar compras.');
        }

        $isAssignee = $ticket['AssignedUserId'] !== null && (string) $ticket['AssignedUserId'] === panel_user_id();

        if (! panel_is_admin() && ! $isAssignee) {
            return redirect()->back()->with('error', 'Solo el administrador o el responsable del ticket crea compras.');
        }

        if (! Purchases::canCreateFrom($ticket)) {
            return redirect()->back()->with('error', 'Solo se crean compras desde tickets de tipo incidente o requerimiento.');
        }

        if ($ticket['Status'] === 'cerrado') {
            return redirect()->back()->with('error', self::CLOSED_MESSAGE);
        }

        $item = trim((string) $this->request->getPost('Item'));
        $note = trim((string) $this->request->getPost('Description'));

        if ($item === '' || mb_strlen($item) > 120) {
            return redirect()->back()->withInput()->with('error', 'Indica qué se va a comprar (máximo 120 caracteres).');
        }

        $data = [
            'CodCompanies'   => $ticket['CodCompanies'],
            'CodBranches'    => $ticket['CodBranches'],
            'RequesterEmail' => $ticket['RequesterEmail'],
            'Subject'        => 'Compra: ' . $item,
            'IdCategory'     => $ticket['IdCategory'],
            'Priority'       => $ticket['Priority'],
            'Status'         => 'abierto',
            'AssignedUserId' => panel_user_id(),
            'IsPurchase'     => 1,
            'ParentTicketId' => $id,
        ];

        if (! empty($ticket['IdSubCategory'])) {
            $data['IdSubCategory'] = $ticket['IdSubCategory'];
        }

        if (! $model->skipValidation(true)->insert($data)) {
            return redirect()->back()->with('error', 'No se pudo crear la compra.');
        }

        $purchaseId = (int) $model->getInsertID();

        model(TicketMessageModel::class)->insert([
            'IdTicket'   => $purchaseId,
            'SenderType' => 'agente',
            'SenderName' => $this->user['name'],
            'Message'    => 'Compra generada desde ' . ticket_code($id) . ' (' . $ticket['Subject'] . ').' . ($note !== '' ? "\n" . $note : ''),
        ]);

        return redirect()->to(site_url("panel/tickets/{$purchaseId}"))
            ->with('success', 'Compra ' . ticket_code($purchaseId) . ' creada desde ' . ticket_code($id) . '.');
    }

    /**
     * POST /panel/tickets/{id}/tomar
     * El usuario se asigna el ticket (técnico: solo si no tiene responsable).
     */
    public function take(int $id)
    {
        $model  = model(TicketModel::class);
        $ticket = $model->find($id);

        if ($ticket === null) {
            return redirect()->to(site_url('panel/tickets'))->with('error', 'El ticket no existe.');
        }

        if ($ticket['Status'] === 'cerrado') {
            return redirect()->back()->with('error', self::CLOSED_MESSAGE);
        }

        if ($ticket['AssignedUserId'] !== null && ! panel_is_admin()) {
            return redirect()->back()->with('error', 'Este ticket ya tiene responsable. Solo el administrador puede reasignarlo.');
        }

        $data = ['AssignedUserId' => panel_user_id()];

        if ($ticket['Status'] === 'abierto') {
            $data['Status'] = 'en_progreso';
        }

        $model->skipValidation(true)->update($id, $data);
        model(TicketChangeModel::class)->record($id, $ticket, $data, $this->user);

        if ((string) $ticket['AssignedUserId'] !== panel_user_id() && TicketTimeLogModel::available()) {
            model(TicketTimeLogModel::class)->stop($id);
        }

        $this->notifyRequester($ticket, $data);

        return redirect()->to(site_url("panel/tickets/{$id}"))->with('success', 'Ahora eres el responsable de este ticket.');
    }

    /**
     * POST /panel/tickets/{id}/tiempo/iniciar
     * El responsable inicia el cronómetro de trabajo del ticket.
     */
    public function startTimer(int $id)
    {
        $model  = model(TicketModel::class);
        $ticket = $model->find($id);
        $back   = redirect()->to(site_url("panel/tickets/{$id}"));

        if ($ticket === null || (string) ($ticket['AssignedUserId'] ?? '') !== panel_user_id()) {
            return $back->with('error', 'Solo el responsable del ticket puede iniciar el tiempo.');
        }

        if (! TicketTimeLogModel::available()) {
            return $back->with('error', 'Falta crear la tabla TicketTimeLogs (app/Database/sql/TiempoDeTrabajo.sql).');
        }

        if ($ticket['Status'] === 'cerrado') {
            return $back->with('error', 'El ticket está cerrado.');
        }

        $timer = model(TicketTimeLogModel::class);

        if ($timer->runningFor($id) !== null) {
            return $back->with('error', 'El tiempo ya está corriendo.');
        }

        $timer->start($id, panel_user_id(), (string) ($this->user['name'] ?? panel_user_id()));

        if ($ticket['Status'] === 'abierto') {
            $model->skipValidation(true)->update($id, ['Status' => 'en_progreso']);
            $this->notifyRequester($ticket, ['Status' => 'en_progreso']);
        }

        return $back->with('success', 'Tiempo iniciado.');
    }

    /**
     * POST /panel/tickets/{id}/tiempo/finalizar
     */
    public function stopTimer(int $id)
    {
        $ticket = model(TicketModel::class)->find($id);
        $back   = redirect()->to(site_url("panel/tickets/{$id}"));

        if ($ticket === null || (! panel_is_admin() && (string) ($ticket['AssignedUserId'] ?? '') !== panel_user_id())) {
            return $back->with('error', 'Solo el responsable o el administrador pueden detener el tiempo.');
        }

        if (! TicketTimeLogModel::available() || model(TicketTimeLogModel::class)->runningFor($id) === null) {
            return $back->with('error', 'El tiempo no está corriendo.');
        }

        model(TicketTimeLogModel::class)->stop($id);

        return $back->with('success', 'Tiempo detenido.');
    }

    /**
     * POST /panel/tickets/{id}/escalar
     * El responsable escala el ticket al administrador explicando el motivo.
     */
    public function escalate(int $id)
    {
        $ticket = model(TicketModel::class)->find($id);
        $reason = trim((string) $this->request->getPost('Reason'));

        if ($ticket === null || (string) ($ticket['AssignedUserId'] ?? '') !== panel_user_id()) {
            return redirect()->back()->with('error', 'Solo el responsable del ticket puede escalarlo.');
        }

        if ($ticket['Status'] === 'cerrado') {
            return redirect()->back()->with('error', self::CLOSED_MESSAGE);
        }

        if (! TicketEscalationModel::available()) {
            return redirect()->back()->with('error', 'Falta crear la tabla TicketEscalations (app/Database/sql/RolesYEscalamientos.sql).');
        }

        $model = model(TicketEscalationModel::class);

        if ($model->activeFor($id) !== null) {
            return redirect()->back()->with('error', 'El ticket ya está escalado.');
        }

        if ($reason === '' || mb_strlen($reason) > 2000) {
            return redirect()->back()->with('error', 'Explica en máximo 2000 caracteres por qué no puedes resolverlo.');
        }

        $model->insert([
            'IdTicket'        => $id,
            'EscalatedBy'     => panel_user_id(),
            'EscalatedByName' => $this->user['name'] ?? panel_user_id(),
            'Reason'          => $reason,
        ]);

        (new TicketNotifier())->requesterEscalated($ticket);

        return redirect()->to(site_url("panel/tickets/{$id}"))->with('success', 'Ticket escalado al administrador.');
    }

    /**
     * POST /panel/tickets/{id}/escalamiento
     * El administrador atiende el escalamiento: deja una nota y puede
     * reasignar el ticket (a sí mismo o a otro técnico).
     */
    public function resolveEscalation(int $id)
    {
        if (! panel_is_admin()) {
            return redirect()->back()->with('error', 'Solo el administrador atiende los escalamientos.');
        }

        $model      = model(TicketEscalationModel::class);
        $escalation = $model->activeFor($id);

        if ($escalation === null) {
            return redirect()->back()->with('error', 'El ticket no tiene un escalamiento activo.');
        }

        $note     = trim((string) $this->request->getPost('ResolutionNote'));
        $assignTo = trim((string) $this->request->getPost('AssignedUserId'));

        if ($assignTo !== '') {
            if ((model(TicketModel::class)->find($id)['Status'] ?? '') === 'cerrado') {
                return redirect()->back()->with('error', self::CLOSED_MESSAGE . ' Atiende el escalamiento sin reasignar.');
            }

            if (db_connect()->table('Users')->where('IdUser', $assignTo)->countAllResults() === 0) {
                return redirect()->back()->with('error', 'El usuario seleccionado no existe.');
            }

            $before = model(TicketModel::class)->find($id);

            model(TicketModel::class)->skipValidation(true)->update($id, ['AssignedUserId' => $assignTo]);

            if ($before !== null) {
                model(TicketChangeModel::class)->record($id, $before, ['AssignedUserId' => $assignTo], $this->user);
            }

            if ($before !== null && (string) $before['AssignedUserId'] !== $assignTo && TicketTimeLogModel::available()) {
                model(TicketTimeLogModel::class)->stop($id);
            }

            if ($before !== null) {
                $this->notifyRequester($before, ['AssignedUserId' => $assignTo]);
            }
        }

        $model->update($escalation['IdEscalation'], [
            'ResolvedAt'     => gmdate('Y-m-d H:i:s'),
            'ResolvedBy'     => panel_user_id(),
            'ResolvedByName' => $this->user['name'] ?? panel_user_id(),
            'ResolutionNote' => mb_substr($note, 0, 2000),
        ]);

        return redirect()->to(site_url("panel/tickets/{$id}"))->with('success', 'Escalamiento atendido.');
    }

    /**
     * POST /panel/tickets/{id}/seguimiento
     * Guarda los campos que llena el área (estado del proyecto, diagnóstico,
     * solución...). Ver Config\Tickets::$areaFields.
     */
    public function followUp(int $id)
    {
        $formKey = (string) $this->request->getPost('FormKey');
        $fields  = $this->config->areaFields[$formKey] ?? null;

        if ($fields === null || model(TicketModel::class)->find($id) === null) {
            return redirect()->to(site_url("panel/tickets/{$id}"))->with('error', 'No hay campos de seguimiento para este ticket.');
        }

        $ticket = model(TicketModel::class)->find($id);

        if (! panel_is_admin() && (string) ($ticket['AssignedUserId'] ?? '') !== panel_user_id()) {
            return redirect()->to(site_url("panel/tickets/{$id}"))->with('error', 'Solo el administrador o el responsable pueden actualizar el seguimiento.');
        }

        if ($ticket['Status'] === 'cerrado') {
            return redirect()->to(site_url("panel/tickets/{$id}"))->with('error', self::CLOSED_MESSAGE);
        }

        try {
            model(TicketFormAnswerModel::class)->saveAreaFields($id, $formKey, $fields, (array) $this->request->getPost('Area'));
        } catch (\Throwable $e) {
            log_message('error', '[Panel] Seguimiento: ' . $e->getMessage());

            return redirect()->to(site_url("panel/tickets/{$id}"))->with('error', 'No se pudo guardar el seguimiento.');
        }

        return redirect()->to(site_url("panel/tickets/{$id}"))->with('success', 'Seguimiento actualizado.');
    }

    /**
     * POST /panel/tickets/{id}/datos
     * Corrige los datos del ticket: compañía, sucursal, categoría,
     * subcategoría, asunto y correo del solicitante (ej. un "Incidente"
     * que en realidad es "Desarrollo"). Queda en el historial de cambios.
     */
    public function editData(int $id)
    {
        $model  = model(TicketModel::class);
        $ticket = $model->find($id);
        $back   = redirect()->to(site_url("panel/tickets/{$id}"));

        if ($ticket === null) {
            return redirect()->to(site_url('panel/tickets'))->with('error', 'El ticket no existe.');
        }

        if ($ticket['Status'] === 'cerrado') {
            return $back->with('error', self::CLOSED_MESSAGE);
        }

        if (! panel_is_admin() && (string) ($ticket['AssignedUserId'] ?? '') !== panel_user_id()) {
            return $back->with('error', 'Solo el administrador o el responsable pueden cambiar los datos del ticket.');
        }

        $post = $this->request->getPost();
        $data = [
            'CodCompanies'   => trim((string) ($post['CodCompanies'] ?? '')),
            'CodBranches'    => trim((string) ($post['CodBranches'] ?? '')),
            'IdCategory'     => (int) ($post['IdCategory'] ?? 0),
            'IdSubCategory'  => (int) ($post['IdSubCategory'] ?? 0) ?: null,
            'Subject'        => trim((string) ($post['Subject'] ?? '')),
            'RequesterEmail' => trim((string) ($post['RequesterEmail'] ?? '')),
        ];

        $errors = [];

        if ($data['Subject'] === '' || mb_strlen($data['Subject']) > 150) {
            $errors['Subject'] = 'El asunto es obligatorio (máximo 150 caracteres).';
        }

        if (! filter_var($data['RequesterEmail'], FILTER_VALIDATE_EMAIL) || mb_strlen($data['RequesterEmail']) > 180) {
            $errors['RequesterEmail'] = 'Correo del solicitante no válido.';
        }

        $branchOk = db_connect()->table('Branches')
            ->where('CodBranches', $data['CodBranches'])
            ->where('CodCompanies', $data['CodCompanies'])
            ->countAllResults() > 0;

        if (! $branchOk) {
            $errors['CodBranches'] = 'La sucursal no pertenece a la compañía seleccionada.';
        }

        $errors += $this->categoryError($data['CodCompanies'], $data['IdCategory'], $data['IdSubCategory']) ?? [];

        if ($errors !== []) {
            return $back->with('error', implode(' ', $errors));
        }

        $changed = array_filter($data, static fn ($value, $field) => (string) ($ticket[$field] ?? '') !== (string) ($value ?? ''), ARRAY_FILTER_USE_BOTH);

        if ($changed === []) {
            return $back->with('success', 'No hubo cambios en los datos.');
        }

        $model->skipValidation(true)->update($id, $changed);
        model(TicketChangeModel::class)->record($id, $ticket, $changed, $this->user);

        return $back->with('success', 'Datos del ticket actualizados.');
    }

    /**
     * POST /panel/tickets/{id}/reabrir
     * Solo el administrador puede reabrir un ticket cerrado.
     */
    public function reopen(int $id)
    {
        $model  = model(TicketModel::class);
        $ticket = $model->find($id);
        $back   = redirect()->to(site_url("panel/tickets/{$id}"));

        if ($ticket === null) {
            return redirect()->to(site_url('panel/tickets'))->with('error', 'El ticket no existe.');
        }

        if (! panel_is_admin()) {
            return $back->with('error', 'Solo el administrador puede reabrir un ticket cerrado.');
        }

        if ($ticket['Status'] !== 'cerrado') {
            return $back->with('error', 'El ticket no está cerrado.');
        }

        $data = ['Status' => $ticket['AssignedUserId'] === null ? 'abierto' : 'en_progreso'];

        $model->skipValidation(true)->update($id, $data);
        model(TicketChangeModel::class)->record($id, $ticket, $data, $this->user);

        $this->notifyRequester($ticket, $data);

        return $back->with('success', 'Ticket reabierto.');
    }

    /** Resultados con los que se da por terminado un ticket sin resolverlo. */
    private const OUTCOMES = [
        'cancelado' => ['label' => 'Cancelado', 'verb' => 'cancelado'],
        'rechazado' => ['label' => 'Rechazado', 'verb' => 'rechazado'],
    ];

    /**
     * Si el último cambio de estado fue un cancelado/rechazado, devuelve su etiqueta.
     *
     * @param list<array<string, mixed>> $changes Historial (más reciente primero)
     */
    private function outcomeFrom(array $changes): ?array
    {
        foreach ($changes as $change) {
            if ($change['Field'] !== 'Status') {
                continue;
            }

            foreach (self::OUTCOMES as $key => $outcome) {
                if ($change['NewValue'] === $outcome['label']) {
                    return $outcome + ['key' => $key, 'by' => $change['UserName'], 'at' => $change['CreatedAt']];
                }
            }

            return null;
        }

        return null;
    }

    /**
     * POST /panel/tickets/{id}/resolver
     * Cancela o rechaza un ticket explicando el motivo. El ticket queda
     * cerrado (solo lectura, el administrador puede reabrirlo) y el
     * solicitante ve el motivo en la conversación.
     */
    public function dismiss(int $id)
    {
        $model   = model(TicketModel::class);
        $ticket  = $model->find($id);
        $back    = redirect()->to(site_url("panel/tickets/{$id}"));
        $outcome = (string) $this->request->getPost('Outcome');
        $reason  = trim((string) $this->request->getPost('Reason'));

        if ($ticket === null) {
            return redirect()->to(site_url('panel/tickets'))->with('error', 'El ticket no existe.');
        }

        if ($ticket['Status'] === 'cerrado') {
            return $back->with('error', self::CLOSED_MESSAGE);
        }

        if (! panel_is_admin() && (string) ($ticket['AssignedUserId'] ?? '') !== panel_user_id()) {
            return $back->with('error', 'Solo el administrador o el responsable pueden cancelar o rechazar el ticket.');
        }

        if (! isset(self::OUTCOMES[$outcome])) {
            return $back->with('error', 'Elige si el ticket se cancela o se rechaza.');
        }

        if ($reason === '' || mb_strlen($reason) > 2000) {
            return $back->with('error', 'Escribe el motivo (máximo 2000 caracteres): el solicitante lo verá.');
        }

        $label = self::OUTCOMES[$outcome]['label'];
        $verb  = self::OUTCOMES[$outcome]['verb'];

        $model->skipValidation(true)->update($id, ['Status' => 'cerrado']);

        if (TicketTimeLogModel::available()) {
            model(TicketTimeLogModel::class)->stop($id);
        }

        if (\App\Models\TicketChangeModel::available()) {
            model(TicketChangeModel::class)->insert([
                'IdTicket' => $id,
                'IdUser'   => (string) $this->user['id'],
                'UserName' => mb_substr((string) ($this->user['name'] ?? $this->user['id']), 0, 150),
                'Field'    => 'Status',
                'OldValue' => config('Tickets')->statuses[$ticket['Status']] ?? $ticket['Status'],
                'NewValue' => $label,
            ]);
        }

        $text = 'Tu solicitud fue ' . $verb . '. Motivo: ' . $reason;

        model(TicketMessageModel::class)->insert([
            'IdTicket'   => $id,
            'SenderType' => 'agente',
            'SenderName' => $this->user['name'],
            'Message'    => $text,
        ]);

        (new TicketNotifier())->chatFromAgent($ticket, $text, (string) $this->user['name']);

        return $back->with('success', 'Ticket ' . $verb . '.');
    }

    /**
     * POST /panel/tickets/{id}/eliminar
     * Borra el ticket y todo lo que depende de él (solo el administrador).
     * Es irreversible; si el ticket ya es un desarrollo/proyecto hay que
     * quitarlo primero de ese seguimiento.
     */
    public function delete(int $id)
    {
        $ticket = model(TicketModel::class)->find($id);

        if ($ticket === null) {
            return redirect()->to(site_url('panel/tickets'))->with('error', 'El ticket no existe.');
        }

        if (! panel_is_admin()) {
            return redirect()->to(site_url("panel/tickets/{$id}"))->with('error', 'Solo el administrador puede eliminar tickets.');
        }

        $db = db_connect();

        if ($db->tableExists('Developments') && $db->table('Developments')->where('IdTicket', $id)->countAllResults() > 0) {
            return redirect()->to(site_url("panel/tickets/{$id}"))->with('error', 'El ticket tiene seguimiento de desarrollo/proyecto. Elimina primero ese seguimiento.');
        }

        $files = $db->table('TicketAttachments')->select('FilePath')->where('TicketId', $id)->get()->getResultArray();

        $db->transBegin();

        try {
            foreach (['TicketMessages', 'TicketAttachments', 'TicketEscalations', 'TicketFormAnswers', 'TicketTimeLogs', 'TicketChanges'] as $table) {
                if ($db->tableExists($table)) {
                    $db->table($table)->where($table === 'TicketAttachments' ? 'TicketId' : 'IdTicket', $id)->delete();
                }
            }

            $db->table('Tickets')->where('IdTicket', $id)->delete();

            if ($db->transStatus() === false) {
                throw new \RuntimeException('Error de base de datos al eliminar el ticket.');
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', '[Panel] Eliminar ticket: ' . $e->getMessage());

            return redirect()->to(site_url("panel/tickets/{$id}"))->with('error', 'No fue posible eliminar el ticket.');
        }

        // Los archivos se borran después de confirmar la transacción.
        $base = realpath(WRITEPATH . 'uploads');

        foreach ($files as $file) {
            if (preg_match('#^https?://#i', (string) $file['FilePath']) || $base === false) {
                continue;
            }

            $path = realpath(WRITEPATH . 'uploads/' . ltrim((string) $file['FilePath'], '/\\'));

            if ($path !== false && str_starts_with($path, $base . DIRECTORY_SEPARATOR) && is_file($path)) {
                @unlink($path);
            }
        }

        return redirect()->to(site_url('panel/tickets'))->with('success', 'Ticket ' . ticket_code($id) . ' eliminado.');
    }

    /**
     * La categoría debe ofrecerse en la compañía y la subcategoría
     * pertenecer a la categoría.
     *
     * @return array<string, string>|null
     */
    private function categoryError(string $company, int $category, ?int $subcategory): ?array
    {
        if ($category <= 0 || ! CategoryCompanies::allows($category, $company)) {
            return ['IdCategory' => 'La categoría no está disponible para la compañía seleccionada.'];
        }

        if ($subcategory !== null && db_connect()->table('SubCategory')
            ->where('IdSubCategory', $subcategory)
            ->where('IdCategory', $category)
            ->countAllResults() === 0) {
            return ['IdSubCategory' => 'La subcategoría no pertenece a la categoría seleccionada.'];
        }

        return null;
    }

    /**
     * GET /panel/tickets/{id}/adjuntos/{attachmentId}
     * Descarga un adjunto guardado en writable/uploads.
     */
    public function attachment(int $id, int $attachmentId)
    {
        $file = db_connect()->table('TicketAttachments')
            ->where('AttachmentId', $attachmentId)
            ->where('TicketId', $id)
            ->get()
            ->getRowArray();

        if ($file === null) {
            return redirect()->to(site_url("panel/tickets/{$id}"))->with('error', 'El adjunto no existe.');
        }

        if (preg_match('#^https?://#i', (string) $file['FilePath'])) {
            return redirect()->to($file['FilePath']);
        }

        $base = realpath(WRITEPATH . 'uploads');
        $path = realpath(WRITEPATH . 'uploads/' . ltrim((string) $file['FilePath'], '/\\'));

        // Evita salir de writable/uploads con rutas manipuladas.
        if ($base === false || $path === false || ! str_starts_with($path, $base . DIRECTORY_SEPARATOR) || ! is_file($path)) {
            return redirect()->to(site_url("panel/tickets/{$id}"))->with('error', 'El archivo del adjunto no se encuentra en el servidor.');
        }

        // ?ver=1: se muestra dentro del modal (imágenes, PDF y texto); sin él se descarga.
        $mime = $this->previewMime((string) $file['FileName']);

        if ($mime !== null && $this->request->getGet('ver') === '1') {
            return $this->response
                ->setHeader('Content-Type', $mime)
                ->setHeader('Content-Disposition', 'inline; filename="' . rawurlencode((string) $file['FileName']) . '"')
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setBody((string) file_get_contents($path));
        }

        return $this->response->download($path, null)->setFileName((string) $file['FileName']);
    }

    /**
     * Tipo MIME de los adjuntos que el navegador puede mostrar en el modal.
     */
    private function previewMime(string $fileName): ?string
    {
        return [
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'pdf'  => 'application/pdf',
            'txt'  => 'text/plain; charset=UTF-8',
        ][strtolower(pathinfo($fileName, PATHINFO_EXTENSION))] ?? null;
    }

    /**
     * Push al solicitante: finalizado (prioridad), nuevo responsable o cambio de estado.
     *
     * @param array<string, mixed> $before Ticket antes del cambio
     * @param array<string, mixed> $data   Campos que se actualizaron
     */
    private function notifyRequester(array $before, array $data): void
    {
        $after    = array_merge($before, $data);
        $notifier = new TicketNotifier();

        $statusChanged   = isset($data['Status']) && $data['Status'] !== $before['Status'];
        $assigneeChanged = array_key_exists('AssignedUserId', $data)
            && $data['AssignedUserId'] !== null
            && (string) $data['AssignedUserId'] !== (string) ($before['AssignedUserId'] ?? '');

        if ($statusChanged && $data['Status'] === 'cerrado') {
            $notifier->requesterStatus($after);
        } elseif ($assigneeChanged) {
            // Un solo aviso aunque además pase de "abierto" a "en progreso".
            $notifier->requesterAssigned($after);
        } elseif ($statusChanged) {
            $notifier->requesterStatus($after);
        }
    }

    /**
     * Respuestas del formulario adicional del ticket (vacío si la tabla
     * TicketFormAnswers aún no existe).
     *
     * @return list<array<string, mixed>>
     */
    private function formAnswers(int $id): array
    {
        try {
            return model(TicketFormAnswerModel::class)->forTicket($id);
        } catch (\Throwable $e) {
            log_message('warning', '[Panel] No se pudieron leer las respuestas del formulario: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param array<string, mixed> $message
     *
     * @return array<string, mixed>
     */
    private function messagePayload(array $message): array
    {
        return [
            'id'   => (int) $message['MessageId'],
            'html' => view('panel/partials/message', ['m' => $message]),
        ];
    }
}
