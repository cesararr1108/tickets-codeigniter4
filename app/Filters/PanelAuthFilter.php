<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Protege las rutas del panel: exige un usuario con sesión iniciada.
 */
class PanelAuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $panelUser = session('panelUser');

        if ($panelUser !== null) {
            // Un usuario inactivado pierde el acceso aunque tenga la sesión abierta.
            $row = db_connect()->table('Users')->select('IsActive')->where('IdUser', $panelUser['id'] ?? '')->get()->getRowArray();

            if ($row !== null && (int) $row['IsActive'] === 1) {
                return null;
            }

            session()->remove('panelUser');

            if ($request->isAJAX()) {
                return service('response')->setStatusCode(401)->setJSON(['message' => 'Tu usuario está inactivo.']);
            }

            return redirect()->to(site_url('login'))->with('error', 'Tu usuario está inactivo o ya no existe.');
        }

        if ($request->isAJAX()) {
            return service('response')
                ->setStatusCode(401)
                ->setJSON(['message' => 'La sesión expiró. Vuelve a iniciar sesión.']);
        }

        session()->set('redirectAfterLogin', current_url(true)->__toString());

        return redirect()->to(site_url('login'));
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
