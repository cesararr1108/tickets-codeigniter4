<?php

namespace App\Controllers\Panel;

use App\Libraries\UserBranches;
use App\Models\UserModel;

/**
 * Usuarios del panel (solo administradores).
 *
 * Roles (tabla Roles): Administrador y Técnico. Ver Config\Tickets::$adminRoles.
 * Los usuarios no se eliminan (sus tickets los referencian): se inactivan.
 */
class Users extends BasePanelController
{
    private const PER_PAGE = 25;

    /**
     * GET /panel/admin/usuarios[?q=&role=&edit=IdUser]
     */
    public function index()
    {
        $db   = db_connect();
        $q    = trim((string) ($this->request->getGet('q') ?? ''));
        $role = trim((string) ($this->request->getGet('role') ?? ''));

        $photo   = UserModel::photoAvailable();
        $builder = $db->table('Users u')
            ->select('u.IdUser, u.FullName, u.Email, u.IsActive, u.RoleId, u.CodCompanies, u.CodBranches, r.Descripcion AS RoleName, c.Companies, b.Branches')
            ->select($photo ? 'u.PhotoPath' : "NULL AS PhotoPath", false)
            ->join('Roles r', 'r.Id = u.RoleId', 'left')
            ->join('Companies c', 'c.CodCompanies = u.CodCompanies', 'left')
            ->join('Branches b', 'b.CodBranches = u.CodBranches', 'left');

        if ($q !== '') {
            $builder->groupStart()->like('u.IdUser', $q)->orLike('u.FullName', $q)->orLike('u.Email', $q)->groupEnd();
        }

        if ($role !== '') {
            $builder->where('u.RoleId', (int) $role);
        }

        $total = (clone $builder)->countAllResults();
        $page  = max(1, (int) ($this->request->getGet('page') ?? 1));
        $rows  = $builder->orderBy('u.IsActive', 'DESC')
            ->orderBy('u.FullName', 'ASC')
            ->limit(self::PER_PAGE, ($page - 1) * self::PER_PAGE)
            ->get()
            ->getResultArray();

        $editId = (string) ($this->request->getGet('edit') ?? '');
        $edit   = $editId === '' ? null : $db->table('Users')
            ->select('IdUser, FullName, Email, IsActive, RoleId, CodCompanies, CodBranches')
            ->select($photo ? 'PhotoPath' : 'NULL AS PhotoPath', false)
            ->where('IdUser', $editId)
            ->get()
            ->getRowArray();

        $extras = UserBranches::extrasFor(array_map('strval', array_column($rows, 'IdUser')));

        if ($edit !== null) {
            $edit['ExtraBranches'] = UserBranches::extrasFor([(string) $edit['IdUser']])[(string) $edit['IdUser']] ?? [];
        }

        $branchNames = array_column($db->table('Branches')->select('CodBranches, Branches')->get()->getResultArray(), 'Branches', 'CodBranches');

        return $this->render('admin/users', [
            'active'    => 'users',
            'title'     => 'Usuarios',
            'rows'      => $rows,
            'total'     => $total,
            'page'      => $page,
            'pages'     => max(1, (int) ceil($total / self::PER_PAGE)),
            'q'         => $q,
            'role'      => $role,
            'edit'      => $edit,
            'roles'     => $db->table('Roles')->orderBy('Descripcion')->get()->getResultArray(),
            'companies' => $db->table('Companies')->orderBy('Companies')->get()->getResultArray(),
            'adminRoles' => array_map('mb_strtolower', $this->config->adminRoles),
            'extras'    => $extras,
            'branchNames' => $branchNames,
            'allBranches' => $db->table('Branches b')
                ->select('b.CodBranches, b.Branches, c.Companies')
                ->join('Companies c', 'c.CodCompanies = b.CodCompanies', 'left')
                ->orderBy('c.Companies')->orderBy('b.Branches')
                ->get()->getResultArray(),
            'extrasAvailable' => UserBranches::available(),
            'photoAvailable'  => $photo,
            'errors'    => session()->getFlashdata('errors') ?? [],
        ]);
    }

    /**
     * POST /panel/admin/usuarios
     */
    public function create()
    {
        $data   = $this->payload();
        $errors = $this->validateUser($data, null);

        if ($errors === [] && ($photoError = $this->checkPhoto()) !== null) {
            $errors['Photo'] = $photoError;
        }

        if ($errors !== []) {
            return redirect()->back()->withInput()->with('errors', $errors);
        }

        model(UserModel::class)->skipValidation(true)->insert([
            'IdUser'       => $data['IdUser'],
            'FullName'     => $data['FullName'],
            'Email'        => $data['Email'],
            'PasswordHash' => password_hash($data['Password'], PASSWORD_DEFAULT),
            'RoleId'       => $data['RoleId'],
            'CodCompanies' => $data['CodCompanies'],
            'CodBranches'  => $data['CodBranches'],
            'IsActive'     => $data['IsActive'],
        ]);

        UserBranches::saveExtras($data['IdUser'], $data['ExtraBranches']);
        $this->savePhoto($data['IdUser'], null);

        return redirect()->to(site_url('panel/admin/usuarios'))->with('success', 'Usuario ' . $data['IdUser'] . ' creado.');
    }

    /**
     * POST /panel/admin/usuarios/update/{IdUser}
     */
    public function update(string $id)
    {
        $model    = model(UserModel::class);
        $existing = $model->find($id);

        if ($existing === null) {
            return redirect()->to(site_url('panel/admin/usuarios'))->with('error', 'El usuario no existe.');
        }

        $data   = $this->payload();
        $errors = $this->validateUser($data, $existing);

        if ($errors === [] && ($photoError = $this->checkPhoto()) !== null) {
            $errors['Photo'] = $photoError;
        }

        if ($errors !== []) {
            return redirect()->to(site_url('panel/admin/usuarios?edit=' . rawurlencode($id)))->withInput()->with('errors', $errors);
        }

        $update = [
            'FullName'     => $data['FullName'],
            'Email'        => $data['Email'],
            'RoleId'       => $data['RoleId'],
            'CodCompanies' => $data['CodCompanies'],
            'CodBranches'  => $data['CodBranches'],
            'IsActive'     => $data['IsActive'],
        ];

        if ($data['Password'] !== '') {
            $update['PasswordHash'] = password_hash($data['Password'], PASSWORD_DEFAULT);
        }

        $model->skipValidation(true)->update($id, $update);

        UserBranches::saveExtras($id, $data['ExtraBranches']);
        $this->savePhoto($id, $existing['PhotoPath'] ?? null);

        // La propia foto se refresca en la sesión.
        if ($id === panel_user_id()) {
            $fresh = db_connect()->table('Users')->select(UserModel::photoAvailable() ? 'PhotoPath' : 'NULL AS PhotoPath', false)->where('IdUser', $id)->get()->getRowArray();
            $user  = session('panelUser');
            $user['photo'] = ! empty($fresh['PhotoPath']) ? (string) $fresh['PhotoPath'] : null;
            session()->set('panelUser', $user);
        }

        return redirect()->to(site_url('panel/admin/usuarios'))->with('success', 'Usuario ' . $id . ' actualizado.');
    }

    /** Foto: se acepta hasta este tamaño y se guarda reducida (cuadrada, JPG liviano). */
    private const PHOTO_MAX_UPLOAD = 2 * 1024 * 1024;
    private const PHOTO_SIZE       = 256;
    private const PHOTO_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /**
     * POST /panel/admin/usuarios/estado/{IdUser}
     * Inactiva o activa un usuario sin abrir el formulario.
     */
    public function toggleActive(string $id)
    {
        $model = model(UserModel::class);
        $user  = $model->find($id);
        $back  = redirect()->to(site_url('panel/admin/usuarios'));

        if ($user === null) {
            return $back->with('error', 'El usuario no existe.');
        }

        if ($id === panel_user_id()) {
            return $back->with('error', 'No puedes inactivar tu propio usuario.');
        }

        $active = (int) $user['IsActive'] === 1 ? 0 : 1;
        $model->skipValidation(true)->update($id, ['IsActive' => $active]);

        return $back->with('success', 'Usuario ' . $id . ($active ? ' activado.' : ' inactivado: ya no puede iniciar sesión ni aparece para asignarle tickets.'));
    }

    /**
     * GET /panel/foto/{IdUser}
     */
    public function photo(string $id)
    {
        $row  = UserModel::photoAvailable() ? db_connect()->table('Users')->select('PhotoPath')->where('IdUser', $id)->get()->getRowArray() : null;
        $base = realpath(WRITEPATH . 'uploads');
        $path = empty($row['PhotoPath']) ? false : realpath(WRITEPATH . 'uploads/' . ltrim((string) $row['PhotoPath'], '/\\'));

        if ($base === false || $path === false || ! str_starts_with($path, $base . DIRECTORY_SEPARATOR) || ! is_file($path)) {
            return $this->response->setStatusCode(404)->setBody('Sin foto.');
        }

        return $this->response
            ->setHeader('Content-Type', 'image/jpeg')
            ->setHeader('Cache-Control', 'private, max-age=86400')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setBody((string) file_get_contents($path));
    }

    /**
     * Valida la foto subida (si hay). Devuelve el error o null.
     */
    private function checkPhoto(): ?string
    {
        $file = $this->request->getFile('Photo');

        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        if (! UserModel::photoAvailable()) {
            return 'Falta ejecutar app/Database/sql/ResponsablesSeguimientoYFotos.sql para guardar fotos.';
        }

        if (! $file->isValid()) {
            return $file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE
                ? 'La foto pesa demasiado (máximo 2 MB).'
                : 'No se pudo recibir la foto.';
        }

        if ($file->getSize() > self::PHOTO_MAX_UPLOAD) {
            return 'La foto pesa demasiado (máximo 2 MB). Usa una más pequeña.';
        }

        if (! in_array(strtolower($file->getClientExtension()), self::PHOTO_EXTENSIONS, true)
            || ! in_array((string) $file->getMimeType(), ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return 'La foto debe ser JPG, PNG o WEBP.';
        }

        $info = @getimagesize($file->getRealPath());

        if ($info === false || $info[0] < 64 || $info[1] < 64 || $info[0] > 6000 || $info[1] > 6000) {
            return 'La foto debe medir entre 64 y 6000 píxeles por lado.';
        }

        return function_exists('imagecreatefromstring') ? null : 'El servidor no puede procesar imágenes (falta la extensión GD).';
    }

    /**
     * Guarda la foto subida: recorte cuadrado de 256 px en JPG (unos pocos KB)
     * y quita la anterior. Con "quitar foto" la borra.
     */
    private function savePhoto(string $userId, ?string $previous): void
    {
        if (! UserModel::photoAvailable()) {
            return;
        }

        $model = model(UserModel::class);
        $file  = $this->request->getFile('Photo');
        $dir   = WRITEPATH . 'uploads/avatars';

        if ($file !== null && $file->isValid() && $file->getError() !== UPLOAD_ERR_NO_FILE) {
            $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));

            if ($source === false) {
                return;
            }

            $w    = imagesx($source);
            $h    = imagesy($source);
            $side = min($w, $h);
            $out  = imagecreatetruecolor(self::PHOTO_SIZE, self::PHOTO_SIZE);

            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
            imagecopyresampled($out, $source, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), self::PHOTO_SIZE, self::PHOTO_SIZE, $side, $side);

            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }

            $name = bin2hex(random_bytes(8)) . '.jpg';
            imagejpeg($out, $dir . '/' . $name, 80);

            $model->skipValidation(true)->update($userId, ['PhotoPath' => 'avatars/' . $name]);
            $this->dropPhoto($previous);

            return;
        }

        if ($this->request->getPost('RemovePhoto') === '1' && $previous !== null && $previous !== '') {
            $model->skipValidation(true)->update($userId, ['PhotoPath' => null]);
            $this->dropPhoto($previous);
        }
    }

    private function dropPhoto(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $base = realpath(WRITEPATH . 'uploads');
        $full = realpath(WRITEPATH . 'uploads/' . ltrim($path, '/\\'));

        if ($base !== false && $full !== false && str_starts_with($full, $base . DIRECTORY_SEPARATOR) && is_file($full)) {
            @unlink($full);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        $post = $this->request->getPost();

        $main = trim((string) ($post['CodBranches'] ?? ''));

        return [
            'IdUser'       => trim((string) ($post['IdUser'] ?? '')),
            'FullName'     => trim((string) ($post['FullName'] ?? '')),
            'Email'        => mb_strtolower(trim((string) ($post['Email'] ?? ''))),
            'Password'     => (string) ($post['Password'] ?? ''),
            'RoleId'       => (int) ($post['RoleId'] ?? 0),
            'CodCompanies' => trim((string) ($post['CodCompanies'] ?? '')),
            'CodBranches'  => $main,
            'IsActive'     => empty($post['IsActive']) ? 0 : 1,
            // Sedes adicionales (la principal no se repite).
            'ExtraBranches' => array_values(array_diff(array_unique(array_filter(array_map(
                static fn ($v) => trim((string) $v),
                (array) ($post['ExtraBranches'] ?? []),
            ))), [$main])),
        ];
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing null al crear
     *
     * @return array<string, string>
     */
    private function validateUser(array $data, ?array $existing): array
    {
        $db     = db_connect();
        $errors = [];
        $isNew  = $existing === null;

        if ($isNew) {
            if (! preg_match('/^[A-Za-z0-9._-]{3,20}$/', $data['IdUser'])) {
                $errors['IdUser'] = 'Entre 3 y 20 caracteres: letras, números, punto, guion o guion bajo.';
            } elseif ($db->table('Users')->where('IdUser', $data['IdUser'])->countAllResults() > 0) {
                $errors['IdUser'] = 'Ya existe un usuario con ese nombre.';
            }
        }

        if ($data['FullName'] === '' || mb_strlen($data['FullName']) > 50) {
            $errors['FullName'] = 'Escribe el nombre (máximo 50 caracteres).';
        }

        if (! filter_var($data['Email'], FILTER_VALIDATE_EMAIL) || mb_strlen($data['Email']) > 180) {
            $errors['Email'] = 'Correo no válido.';
        } else {
            $dupe = $db->table('Users')->where('Email', $data['Email']);
            if (! $isNew) {
                $dupe->where('IdUser !=', $existing['IdUser']);
            }
            if ($dupe->countAllResults() > 0) {
                $errors['Email'] = 'Ese correo ya lo usa otro usuario.';
            }
        }

        if ($isNew || $data['Password'] !== '') {
            if (mb_strlen($data['Password']) < 8) {
                $errors['Password'] = 'Mínimo 8 caracteres.';
            }
        }

        $role = $db->table('Roles')->where('Id', $data['RoleId'])->get()->getRowArray();

        if ($role === null) {
            $errors['RoleId'] = 'Selecciona un rol.';
        }

        $branchOk = $db->table('Branches')
            ->where('CodBranches', $data['CodBranches'])
            ->where('CodCompanies', $data['CodCompanies'])
            ->countAllResults() > 0;

        if ($data['CodCompanies'] === '') {
            $errors['CodCompanies'] = 'Selecciona la compañía.';
        } elseif (! $branchOk) {
            $errors['CodBranches'] = 'Selecciona una sucursal de la compañía.';
        }

        // Sedes adicionales: deben existir.
        if ($data['ExtraBranches'] !== []) {
            $found = $db->table('Branches')->whereIn('CodBranches', $data['ExtraBranches'])->countAllResults();

            if ($found !== count($data['ExtraBranches'])) {
                $errors['ExtraBranches'] = 'Alguna de las sedes seleccionadas no existe.';
            }
        }

        // Evita que el administrador se quite el acceso a sí mismo.
        if (! $isNew && (string) $existing['IdUser'] === panel_user_id()) {
            $adminRoles = array_map('mb_strtolower', $this->config->adminRoles);

            if (! $data['IsActive']) {
                $errors['IsActive'] = 'No puedes inactivar tu propio usuario.';
            }

            if ($role !== null && $adminRoles !== [] && ! in_array(mb_strtolower($role['Descripcion']), $adminRoles, true) && panel_admins_exist()) {
                $errors['RoleId'] = 'No puedes quitarte el rol de administrador.';
            }
        }

        return $errors;
    }
}
