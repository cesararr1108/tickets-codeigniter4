<?php

namespace App\Controllers\Api;

use App\Libraries\CategoryCompanies;
use App\Libraries\DevelopmentBoard;
use App\Libraries\Purchases;
use App\Libraries\TicketNotifier;
use App\Models\TicketAttachmentModel;
use App\Models\TicketEscalationModel;
use App\Models\TicketFormAnswerModel;
use App\Models\TicketMessageModel;
use App\Models\TicketModel;
use CodeIgniter\HTTP\Files\UploadedFile;

class TicketController extends BaseApiController
{
    protected string $modelName = TicketModel::class;

    /** Tamaño máximo por archivo adjunto (bytes). */
    private const MAX_FILE_SIZE = 10 * 1024 * 1024;

    /** Extensiones permitidas para adjuntos. */
    private const ALLOWED_EXTENSIONS = [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'zip', 'rar', 'msg', 'eml',
    ];

    /**
     * POST /tickets
     *
     * Acepta JSON o multipart/form-data con:
     *   - campos del ticket (CodCompanies, CodBranches, Subject, ...)
     *   - Description (opcional): se guarda como primer mensaje
     *   - FormKey + Answers (opcional): respuestas del formulario adicional;
     *     Answers es una lista [{key, label, value}] (o su JSON en multipart)
     *   - file / files[] (opcional): adjuntos
     *
     * Todo se guarda en una transacción: si algo falla no queda nada a medias.
     */
    public function create()
    {
        $payload = $this->request->getPost() ?: $this->getPayload();

        $answers = $payload['Answers'] ?? [];
        if (is_string($answers)) {
            $answers = json_decode($answers, true) ?: [];
        }

        $formKey     = trim((string) ($payload['FormKey'] ?? ''));
        $description = trim((string) ($payload['Description'] ?? ''));
        $senderName  = trim((string) ($payload['SenderName'] ?? ($payload['RequesterEmail'] ?? '')));

        $files = $this->uploadedFiles();

        foreach ($files as $file) {
            if ($error = $this->fileError($file)) {
                return $this->failValidationErrors(['file' => $error]);
            }
        }

        $ticketFields = array_intersect_key($payload, array_flip([
            'CodCompanies', 'CodBranches', 'AssignedUserId', 'RequesterEmail',
            'Subject', 'IdCategory', 'IdSubCategory', 'Priority', 'Status',
        ]));

        $category = (int) ($ticketFields['IdCategory'] ?? 0);

        if ($category > 0 && ! CategoryCompanies::allows($category, trim((string) ($ticketFields['CodCompanies'] ?? '')))) {
            return $this->failValidationErrors(['IdCategory' => 'La categoría no está disponible para la compañía seleccionada.']);
        }

        $db    = db_connect();
        $model = model(TicketModel::class);

        $db->transBegin();

        try {
            if (! $model->insert($ticketFields)) {
                $db->transRollback();

                return $this->failValidationErrors($model->errors());
            }

            $id = (int) $model->getInsertID();

            if ($description !== '') {
                model(TicketMessageModel::class)->insert([
                    'IdTicket'   => $id,
                    'SenderType' => 'cliente',
                    'SenderName' => mb_substr($senderName !== '' ? $senderName : 'Solicitante', 0, 150),
                    'Message'    => $description,
                ]);
            }

            if ($formKey !== '' && is_array($answers) && $answers !== []) {
                model(TicketFormAnswerModel::class)->saveForTicket($id, $formKey, $answers);
            }

            foreach ($files as $file) {
                $this->storeAttachment($id, $file);
            }

            if ($db->transStatus() === false) {
                throw new \RuntimeException('Error de base de datos al guardar el ticket.');
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', '[API tickets] ' . $e->getMessage());

            return $this->failServerError('No fue posible guardar el ticket.');
        }

        $ticket = $model->find($id);

        (new TicketNotifier())->ticketCreated($ticket);

        return $this->respondCreated($ticket);
    }

    /**
     * PUT/PATCH /tickets/{id}
     * Un ticket cerrado no se puede modificar.
     */
    public function update($id = null)
    {
        if ($error = $this->closedError($id)) {
            return $error;
        }

        return parent::update($id);
    }

    /**
     * Respuesta 409 si el ticket está cerrado (null si se puede modificar).
     */
    private function closedError($id)
    {
        $ticket = $this->model()->find($id);

        if ($ticket !== null && $ticket['Status'] === 'cerrado') {
            return $this->fail('El ticket está cerrado y no se puede modificar.', 409);
        }

        return null;
    }

    /** Estados que cuentan como pendientes / resueltos en "Mis tickets". */
    private const PENDING_STATUSES  = ['abierto', 'en_progreso'];
    private const RESOLVED_STATUSES = ['cerrado'];

    /**
     * GET /tickets/mine?email=...&status=pendientes|resueltos&from=AAAA-MM-DD&to=AAAA-MM-DD&page=1&perPage=5
     *
     * Tickets del solicitante (por correo), paginados, más el conteo de
     * pendientes y resueltos para las pestañas y el badge del widget.
     * from / to (opcionales) filtran por fecha de creación, ambas incluidas.
     */
    public function mine()
    {
        $email = trim((string) $this->request->getGet('email'));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->failValidationErrors(['email' => 'Indica el correo del solicitante.']);
        }

        $status  = $this->request->getGet('status') === 'resueltos' ? 'resueltos' : 'pendientes';
        $perPage = max(1, min(50, (int) ($this->request->getGet('perPage') ?: 5)));
        $page    = max(1, (int) ($this->request->getGet('page') ?: 1));

        $from = $this->dateParam('from');
        $to   = $this->dateParam('to');

        if ($from !== null && $to !== null && $from > $to) {
            return $this->failValidationErrors(['from' => 'La fecha inicial no puede ser mayor que la final.']);
        }

        $db = db_connect();

        // Rango de fechas: [from 00:00, to + 1 día 00:00)
        $inRange = static function ($builder, string $column) use ($from, $to) {
            if ($from !== null) {
                $builder->where($column . ' >=', $from . ' 00:00:00');
            }
            if ($to !== null) {
                $builder->where($column . ' <', date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00');
            }

            return $builder;
        };

        // Las compras son internas de TI: no se muestran al solicitante.
        $count = static fn (array $statuses) => $inRange(Purchases::exclude($db->table('Tickets'))
            ->where('RequesterEmail', $email)
            ->whereIn('Status', $statuses), 'CreatedAt')
            ->countAllResults();

        $counts = [
            'pendientes' => $count(self::PENDING_STATUSES),
            'resueltos'  => $count(self::RESOLVED_STATUSES),
        ];

        $total = $counts[$status];
        $pages = max(1, (int) ceil($total / $perPage));
        $page  = min($page, $pages);

        $builder = $db->table('Tickets t')
            ->select('t.IdTicket, t.Subject, t.Status, t.Priority, t.CreatedAt, cat.Category, sc.SubCategory, u.FullName AS AssignedName')
            ->join('Category cat', 'cat.IdCategory = t.IdCategory', 'left')
            ->join('SubCategory sc', 'sc.IdSubCategory = t.IdSubCategory', 'left')
            ->join('Users u', 'u.IdUser = t.AssignedUserId', 'left');

        if (TicketEscalationModel::available()) {
            $builder->select('(SELECT COUNT(*) FROM TicketEscalations e WHERE e.IdTicket = t.IdTicket AND e.ResolvedAt IS NULL) AS Escalated', false);
        }

        $rows = $inRange(Purchases::exclude($builder, 't'), 't.CreatedAt')
            ->where('t.RequesterEmail', $email)
            ->whereIn('t.Status', $status === 'resueltos' ? self::RESOLVED_STATUSES : self::PENDING_STATUSES)
            ->orderBy('t.CreatedAt', 'DESC')
            ->orderBy('t.IdTicket', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();

        return $this->respond([
            'data'    => $rows,
            'status'  => $status,
            'page'    => $page,
            'perPage' => $perPage,
            'pages'   => $pages,
            'total'   => $total,
            'counts'  => $counts,
            'from'    => $from,
            'to'      => $to,
        ]);
    }

    /**
     * POST /tickets/{id}/responder
     * Body: { email, name, message }
     *
     * El solicitante escribe en la conversación de su ticket. Solo si el
     * correo coincide con el del ticket y el ticket no está cerrado.
     */
    public function requesterReply($id = null)
    {
        $payload = $this->getPayload();
        $email   = trim((string) ($payload['email'] ?? ''));
        $name    = trim((string) ($payload['name'] ?? ''));
        $message = trim((string) ($payload['message'] ?? ''));

        $ticket = $this->model()->find((int) $id);

        if ($ticket === null || $email === '' || strcasecmp((string) $ticket['RequesterEmail'], $email) !== 0) {
            return $this->failNotFound('Ticket no encontrado.');
        }

        if ($ticket['Status'] === 'cerrado') {
            return $this->failValidationErrors(['message' => 'El ticket está resuelto; crea uno nuevo si necesitas más ayuda.']);
        }

        if ($message === '') {
            return $this->failValidationErrors(['message' => 'Escribe un mensaje.']);
        }

        if (mb_strlen($message) > 4000) {
            return $this->failValidationErrors(['message' => 'El mensaje supera los 4000 caracteres.']);
        }

        $model = model(TicketMessageModel::class);

        $saved = $model->insert([
            'IdTicket'   => (int) $id,
            'SenderType' => 'cliente',
            'SenderName' => mb_substr($name !== '' ? $name : $email, 0, 150),
            'Message'    => $message,
        ]);

        if ($saved === false) {
            return $this->failValidationErrors($model->errors());
        }

        $row = $model->find($model->getInsertID());

        (new TicketNotifier())->chatFromRequester($ticket, $message, (string) $row['SenderName']);

        return $this->respondCreated([
            'sender'    => $row['SenderName'],
            'type'      => $row['SenderType'],
            'message'   => $row['Message'],
            'createdAt' => $row['CreatedAt'],
        ]);
    }

    /**
     * Fecha AAAA-MM-DD del query string, o null si no viene o no es válida.
     */
    private function dateParam(string $name): ?string
    {
        $value = trim((string) $this->request->getGet($name));
        $date  = \DateTime::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * GET /tickets/{id}/detalle?email=...
     *
     * Detalle de un ticket para su solicitante: datos, respuestas del
     * formulario, seguimiento de TI, conversación y adjuntos. Solo responde
     * si el correo coincide con el del ticket.
     */
    public function requesterDetail($id = null)
    {
        $email = trim((string) $this->request->getGet('email'));

        $ticket = db_connect()->table('Tickets t')
            ->select('t.IdTicket, t.Subject, t.Status, t.Priority, t.CreatedAt, t.RequesterEmail,
                c.Companies, b.Branches, cat.Category, sc.SubCategory, u.FullName AS AssignedName')
            ->join('Companies c', 'c.CodCompanies = t.CodCompanies', 'left')
            ->join('Branches b', 'b.CodBranches = t.CodBranches', 'left')
            ->join('Category cat', 'cat.IdCategory = t.IdCategory', 'left')
            ->join('SubCategory sc', 'sc.IdSubCategory = t.IdSubCategory', 'left')
            ->join('Users u', 'u.IdUser = t.AssignedUserId', 'left')
            ->where('t.IdTicket', (int) $id)
            ->get()
            ->getRowArray();

        if ($ticket === null || $email === '' || strcasecmp((string) $ticket['RequesterEmail'], $email) !== 0) {
            return $this->failNotFound('Ticket no encontrado.');
        }

        $answers = [];
        $followUp = [];

        try {
            $rows       = model(TicketFormAnswerModel::class)->forTicket((int) $id);
            $formKey    = $rows[0]['FormKey'] ?? null;
            $areaFields = $formKey !== null ? (config('Tickets')->areaFields[$formKey] ?? []) : [];

            foreach ($rows as $row) {
                $item = ['label' => $row['Label'], 'value' => (string) $row['Value']];

                if (isset($areaFields[$row['FieldKey']])) {
                    if ($item['value'] !== '') {
                        $followUp[] = $item;
                    }
                } else {
                    $answers[] = $item;
                }
            }
        } catch (\Throwable $e) {
            log_message('warning', '[API tickets] Respuestas del formulario: ' . $e->getMessage());
        }

        $messages = array_map(static fn ($m) => [
            'sender'    => $m['SenderName'],
            'type'      => $m['SenderType'],
            'message'   => $m['Message'],
            'createdAt' => $m['CreatedAt'],
        ], model(TicketMessageModel::class)->forTicket((int) $id));

        $attachmentRows = model(TicketAttachmentModel::class)
            ->where('TicketId', (int) $id)
            ->findAll();

        // Nombres (formato de siempre) y, aparte, los archivos para poder abrirlos.
        $attachments = array_map(static fn ($a) => $a['FileName'], $attachmentRows);
        $files       = array_map(static fn ($a) => [
            'id'        => (int) $a['AttachmentId'],
            'name'      => $a['FileName'],
            'createdAt' => $a['CreatedAt'] ?? null,
        ], $attachmentRows);

        unset($ticket['RequesterEmail']);

        // Estado de escalamiento visible para el solicitante (sin el motivo interno).
        $escalation = model(TicketEscalationModel::class)->activeFor((int) $id);
        $ticket['Escalated']   = $escalation !== null;
        $ticket['EscalatedAt'] = $escalation['CreatedAt'] ?? null;

        return $this->respond([
            'ticket'      => $ticket,
            'answers'     => $answers,
            'followUp'    => $followUp,
            'messages'    => $messages,
            'attachments' => $attachments,
            'files'       => $files,
            'development' => $this->developmentProgress((int) $id),
        ]);
    }

    /**
     * Avance del desarrollo o proyecto que nació de este ticket (null si no
     * lo tiene). Un solo ticket: el del solicitante es el del desarrollo, así
     * que él ve el progreso en su widget y sus comentarios (el chat del
     * ticket) llegan al equipo en la ficha del desarrollo. Solo datos
     * pensados para el solicitante: sin presupuesto ni incidentes internos.
     *
     * @return array<string, mixed>|null
     */
    private function developmentProgress(int $ticketId): ?array
    {
        try {
            if (! DevelopmentBoard::available()) {
                return null;
            }

            $dev = (new DevelopmentBoard())->findByTicket($ticketId);

            if ($dev === null) {
                return null;
            }

            $tasks = db_connect()->table('DevelopmentTasks')
                ->select('Description, DueDate, DoneAt')
                ->where('IdDevelopment', (int) $dev['IdDevelopment'])
                ->orderBy('DueDate')
                ->orderBy('IdTask')
                ->get()
                ->getResultArray();

            return [
                'code'      => $dev['Code'],
                'kind'      => $dev['Kind'],
                'state'     => $dev['State'],
                'stateName' => DevelopmentBoard::STATES[$dev['State']] ?? $dev['State'],
                'progress'  => (int) $dev['Progress'],
                'planMonth' => $dev['PlanMonth'] !== null ? DevelopmentBoard::monthName($dev['PlanMonth']) : null,
                'committed' => $dev['CommittedDate'],
                'estimated' => $dev['EstimatedDate'],
                'delayDays' => (int) $dev['DelayDays'],
                'developer' => $dev['ProgrammerName'] ?? null,
                'approvedAt' => $dev['ApprovedAt'],
                'tasks'     => array_map(static fn ($t) => [
                    'description' => $t['Description'],
                    'dueDate'     => DevelopmentBoard::dateOnly($t['DueDate'] ?? null),
                    'done'        => $t['DoneAt'] !== null,
                ], $tasks),
            ];
        } catch (\Throwable $e) {
            log_message('warning', '[API tickets] Avance del desarrollo: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * GET /tickets/{id}/adjuntos/{attachmentId}?email=...[&descargar=1]
     *
     * Entrega un adjunto del ticket a su solicitante (incluye los que suben
     * los técnicos). Solo si el correo coincide con el del ticket. Por
     * defecto se envía "en línea" para verlo en el widget; con descargar=1
     * se envía como descarga.
     */
    public function requesterAttachment($id = null, $attachmentId = null)
    {
        $email  = trim((string) $this->request->getGet('email'));
        $ticket = $this->model()->find((int) $id);

        if ($ticket === null || $email === '' || strcasecmp((string) $ticket['RequesterEmail'], $email) !== 0) {
            return $this->failNotFound('Ticket no encontrado.');
        }

        $file = model(TicketAttachmentModel::class)
            ->where('TicketId', (int) $id)
            ->where('AttachmentId', (int) $attachmentId)
            ->first();

        if ($file === null) {
            return $this->failNotFound('El adjunto no existe.');
        }

        $base = realpath(WRITEPATH . 'uploads');
        $path = realpath(WRITEPATH . 'uploads/' . ltrim((string) $file['FilePath'], '/\\'));

        // Evita salir de writable/uploads con rutas manipuladas.
        if ($base === false || $path === false || ! str_starts_with($path, $base . DIRECTORY_SEPARATOR) || ! is_file($path)) {
            return $this->failNotFound('El archivo del adjunto no se encuentra en el servidor.');
        }

        if ($this->request->getGet('descargar') === '1') {
            return $this->response->download($path, null)->setFileName((string) $file['FileName']);
        }

        $mime = [
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'pdf'  => 'application/pdf',
            'txt'  => 'text/plain; charset=UTF-8',
        ][strtolower(pathinfo((string) $file['FileName'], PATHINFO_EXTENSION))] ?? null;

        if ($mime === null) {
            return $this->response->download($path, null)->setFileName((string) $file['FileName']);
        }

        return $this->response
            ->setHeader('Content-Type', $mime)
            ->setHeader('Content-Disposition', 'inline; filename="' . rawurlencode((string) $file['FileName']) . '"')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setBody((string) file_get_contents($path));
    }

    /**
     * Archivos enviados como "file" o "files[]".
     *
     * @return list<UploadedFile>
     */
    private function uploadedFiles(): array
    {
        $files = [];

        foreach (['file', 'files'] as $name) {
            $value = $this->request->getFileMultiple($name) ?? [];

            if ($value === [] && ($single = $this->request->getFile($name)) !== null) {
                $value = [$single];
            }

            foreach ($value as $file) {
                if ($file instanceof UploadedFile && $file->getError() !== UPLOAD_ERR_NO_FILE) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    private function fileError(UploadedFile $file): ?string
    {
        if (! $file->isValid()) {
            return 'No se pudo recibir "' . $file->getClientName() . '": ' . $file->getErrorString();
        }

        if ($file->getSize() > self::MAX_FILE_SIZE) {
            return '"' . $file->getClientName() . '" supera el máximo de 10 MB.';
        }

        $extension = strtolower($file->getClientExtension());

        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return 'Tipo de archivo no permitido: "' . $file->getClientName() . '".';
        }

        return null;
    }

    /**
     * Guarda el archivo en writable/uploads/tickets/{id}/ y lo registra.
     * FilePath queda relativo a writable/uploads.
     */
    private function storeAttachment(int $idTicket, UploadedFile $file): void
    {
        $folder = 'tickets/' . $idTicket;
        $name   = bin2hex(random_bytes(10)) . '.' . strtolower($file->getClientExtension());

        $file->move(WRITEPATH . 'uploads/' . $folder, $name);

        $saved = model(TicketAttachmentModel::class)->insert([
            'TicketId' => $idTicket,
            'FileName' => mb_substr($file->getClientName(), 0, 255),
            'FilePath' => $folder . '/' . $name,
        ]);

        if ($saved === false) {
            throw new \RuntimeException('No se pudo registrar el adjunto ' . $file->getClientName());
        }
    }

    /**
     * GET /tickets/{id}/messages
     */
    public function messages($id = null)
    {
        if ($this->model()->find($id) === null) {
            return $this->failNotFound('Ticket no encontrado.');
        }

        $messages = model(TicketMessageModel::class)->forTicket((int) $id);

        return $this->respond($messages);
    }

    /**
     * POST /tickets/{id}/messages
     */
    public function addMessage($id = null)
    {
        if ($this->model()->find($id) === null) {
            return $this->failNotFound('Ticket no encontrado.');
        }

        if ($error = $this->closedError($id)) {
            return $error;
        }

        $model = model(TicketMessageModel::class);
        $data  = $this->getPayload();
        $data['IdTicket'] = (int) $id;

        if (! $model->insert($data)) {
            return $this->failValidationErrors($model->errors());
        }

        $row = $model->find($model->getInsertID());

        if ($row !== null && trim((string) ($row['Message'] ?? '')) !== '') {
            $ticket   = $this->model()->find($id);
            $notifier = new TicketNotifier();

            if ($row['SenderType'] === 'agente') {
                $notifier->chatFromAgent($ticket, $row['Message'], $row['SenderName']);
            } elseif ($this->hasPriorMessages((int) $id, (int) $row['MessageId'])) {
                // El primer mensaje (la descripción) ya se avisó con el ticket nuevo.
                $notifier->chatFromRequester($ticket, $row['Message'], $row['SenderName']);
            }
        }

        return $this->respondCreated($row);
    }

    /**
     * ¿Hay mensajes anteriores en el ticket?
     */
    private function hasPriorMessages(int $ticketId, int $messageId): bool
    {
        return model(TicketMessageModel::class)
            ->where('IdTicket', $ticketId)
            ->where('MessageId <', $messageId)
            ->countAllResults() > 0;
    }

    /**
     * GET /tickets/{id}/attachments
     */
    public function attachments($id = null)
    {
        if ($this->model()->find($id) === null) {
            return $this->failNotFound('Ticket no encontrado.');
        }

        $rows = model(TicketAttachmentModel::class)
            ->where('TicketId', $id)
            ->findAll();

        return $this->respond($rows);
    }

    /**
     * POST /tickets/{id}/attachments
     */
    public function addAttachment($id = null)
    {
        if ($this->model()->find($id) === null) {
            return $this->failNotFound('Ticket no encontrado.');
        }

        if ($error = $this->closedError($id)) {
            return $error;
        }

        $model = model(TicketAttachmentModel::class);
        $data  = $this->getPayload();
        $data['TicketId'] = (int) $id;

        if (! $model->insert($data)) {
            return $this->failValidationErrors($model->errors());
        }

        return $this->respondCreated($model->find($model->getInsertID()));
    }
}
