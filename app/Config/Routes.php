<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', static fn () => redirect()->to(site_url('panel')));

/*
 * Panel web (dashboard de tickets).
 * Requiere sesión iniciada con un usuario de la tabla Users.
 */
$routes->get('login', 'Panel\\Auth::login');
$routes->post('login', 'Panel\\Auth::attempt', ['filter' => 'csrf']);
$routes->get('logout', 'Panel\\Auth::logout');

// Recuperación de contraseña (enlace por correo).
$routes->get('recuperar', 'Panel\\Auth::forgot');
$routes->post('recuperar', 'Panel\\Auth::sendReset', ['filter' => 'csrf']);
$routes->get('restablecer/(:segment)', 'Panel\\Auth::resetForm/$1');
$routes->post('restablecer/(:segment)', 'Panel\\Auth::resetSave/$1', ['filter' => 'csrf']);

$routes->group('panel', ['namespace' => 'App\\Controllers\\Panel', 'filter' => ['panelauth', 'csrf']], static function (RouteCollection $routes) {
    $routes->get('/', 'Dashboard::index');

    $routes->get('tickets', 'Tickets::index');
    $routes->get('tickets/exportar', 'Tickets::export');
    $routes->get('tickets/nuevo', 'Tickets::create');
    $routes->post('tickets', 'Tickets::store');
    $routes->get('tickets/(:num)', 'Tickets::show/$1');
    $routes->post('tickets/(:num)', 'Tickets::update/$1');
    $routes->get('tickets/(:num)/messages', 'Tickets::messages/$1');
    $routes->post('tickets/(:num)/messages', 'Tickets::addMessage/$1');
    $routes->get('tickets/(:num)/adjuntos/(:num)', 'Tickets::attachment/$1/$2');
    $routes->post('tickets/(:num)/seguimiento', 'Tickets::followUp/$1');
    $routes->post('tickets/(:num)/tomar', 'Tickets::take/$1');
    $routes->post('tickets/(:num)/tiempo/iniciar', 'Tickets::startTimer/$1');
    $routes->post('tickets/(:num)/tiempo/finalizar', 'Tickets::stopTimer/$1');
    $routes->post('tickets/(:num)/compra', 'Tickets::createPurchase/$1');
    $routes->post('tickets/(:num)/escalar', 'Tickets::escalate/$1');
    $routes->post('tickets/(:num)/escalamiento', 'Tickets::resolveEscalation/$1');
    $routes->post('tickets/(:num)/datos', 'Tickets::editData/$1');
    $routes->post('tickets/(:num)/reabrir', 'Tickets::reopen/$1');
    $routes->post('tickets/(:num)/resolver', 'Tickets::dismiss/$1');
    $routes->post('tickets/(:num)/eliminar', 'Tickets::delete/$1');

    // Seguimiento de desarrollos (plan del mes, ficha y cierre de mes).
    $routes->get('desarrollos', 'Developments::index');
    $routes->get('desarrollos/todos', 'Developments::all');
    $routes->get('desarrollos/cierre', 'Developments::closing');
    $routes->get('desarrollos/cierre/reporte', 'Developments::report');
    $routes->get('desarrollos/cierre/informe', 'Developments::monthReport');
    $routes->get('desarrollos/proyectos', 'Developments::projects');
    $routes->post('desarrollos/cierre', 'Developments::closeMonth');
    $routes->post('desarrollos/planear', 'Developments::plan');
    $routes->get('desarrollos/(:num)', 'Developments::show/$1');
    $routes->post('desarrollos/(:num)', 'Developments::update/$1');
    $routes->post('desarrollos/(:num)/quitar-plan', 'Developments::unplan/$1');
    $routes->post('desarrollos/orden', 'Developments::reorder');
    $routes->post('desarrollos/(:num)/orden', 'Developments::move/$1');
    $routes->post('desarrollos/(:num)/prioridad', 'Developments::priority/$1');
    $routes->post('desarrollos/(:num)/aprobar', 'Developments::approve/$1');
    $routes->post('desarrollos/(:num)/tareas', 'Developments::addTask/$1');
    $routes->post('desarrollos/(:num)/tareas/(:num)/marcar', 'Developments::toggleTask/$1/$2');
    $routes->post('desarrollos/(:num)/tareas/(:num)/fecha', 'Developments::taskDate/$1/$2');
    $routes->post('desarrollos/(:num)/tareas/(:num)/eliminar', 'Developments::deleteTask/$1/$2');
    $routes->post('desarrollos/(:num)/tareas/(:num)/responsable', 'Developments::taskResponsible/$1/$2');
    $routes->post('desarrollos/(:num)/presupuesto', 'Developments::addBudget/$1');
    $routes->post('desarrollos/(:num)/presupuesto/(:num)', 'Developments::updateBudget/$1/$2');
    $routes->post('desarrollos/(:num)/presupuesto/(:num)/eliminar', 'Developments::deleteBudget/$1/$2');
    $routes->post('desarrollos/(:num)/recursos', 'Developments::addResource/$1');
    $routes->post('desarrollos/(:num)/recursos/(:num)/disponible', 'Developments::resourceReady/$1/$2');
    $routes->post('desarrollos/(:num)/inconvenientes', 'Developments::addIssue/$1');
    $routes->post('desarrollos/(:num)/inconvenientes/(:num)/resolver', 'Developments::resolveIssue/$1/$2');
    $routes->post('desarrollos/(:num)/inconvenientes/(:num)/reprogramar', 'Developments::rescheduleFromIssue/$1/$2');
    $routes->post('desarrollos/(:num)/seguimiento', 'Developments::addFollowUp/$1');
    $routes->post('desarrollos/(:num)/evidencia', 'Developments::addEvidence/$1');
    $routes->get('desarrollos/(:num)/evidencia/(:num)', 'Developments::evidence/$1/$2');

    // Foto de un usuario (la ven todos los que tienen sesión).
    $routes->get('foto/(:segment)', 'Users::photo/$1');

    $routes->get('compras', 'Purchases::index');
    $routes->get('reportes', 'Reports::index');
    $routes->get('catalogo', 'Catalog::index');

    // Administración de catálogos (ver App\Libraries\CatalogAdmin).
    $routes->group('admin', ['filter' => 'paneladmin'], static function (RouteCollection $routes) {
        $routes->get('/', 'Admin::index');

        // Usuarios del panel (antes de las rutas genéricas de catálogos).
        $routes->get('usuarios', 'Users::index');
        $routes->post('usuarios', 'Users::create');
        $routes->post('usuarios/update/(:segment)', 'Users::update/$1');
        $routes->post('usuarios/estado/(:segment)', 'Users::toggleActive/$1');
        // Enrutamiento de notificaciones (compañía -> rol).
        $routes->get('notificaciones', 'NotificationRoutes::index');
        $routes->post('notificaciones', 'NotificationRoutes::create');
        $routes->post('notificaciones/delete/(:num)', 'NotificationRoutes::delete/$1');
        // API key de la API de notificaciones por compañía.
        $routes->post('notificaciones/llaves', 'NotificationRoutes::saveKey');
        $routes->post('notificaciones/llaves/delete/(:segment)', 'NotificationRoutes::deleteKey/$1');
        $routes->get('(:segment)', 'Admin::list/$1');
        $routes->post('(:segment)', 'Admin::create/$1');
        $routes->post('(:segment)/update/(:segment)', 'Admin::update/$1/$2');
        $routes->post('(:segment)/delete/(:segment)', 'Admin::delete/$1/$2');
    });

    // Token push (FCM) del usuario del panel.
    $routes->post('push/token', 'Push::register');
    $routes->post('push/test', 'Push::test');
    $routes->get('lookups/branches', 'Lookups::branches');
    $routes->get('lookups/categories', 'Lookups::categories');
    $routes->get('lookups/subcategories', 'Lookups::subcategories');
});

/*
 * Rutas de la API.
 *
 * Todo el grupo 'api' pasa por el filtro 'apiauth' (app/Filters/ApiAuthFilter.php),
 * que exige en cada petición los headers:
 *   Authorization: Bearer {token}
 *   X-Api-Key: {key}
 * definidos en .env como api.token y api.key.
 *
 * Cada recurso define explícitamente sus 5 rutas CRUD contra el método
 * correspondiente del controlador (index/show/create/update/delete).
 */
// Antes de las rutas GET/POST de /api
$routes->options('(:any)', static function () {
    $response = service('response');

    $response->setHeader('Access-Control-Allow-Origin', '*');
    $response->setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
    $response->setHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Api-Key, Accept');
    $response->setHeader('Access-Control-Max-Age', '3600');

    return $response->setStatusCode(204);
});

$routes->group('api', ['namespace' => 'App\Controllers\Api', 'filter' => 'apiauth'], static function (RouteCollection $routes) {
    // Antes de las rutas GET/POST de /api
    $routes->options('(:any)', static function () {
        $response = service('response');

        $response->setHeader('Access-Control-Allow-Origin', '*');
        $response->setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        $response->setHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Api-Key, Accept');
        $response->setHeader('Access-Control-Max-Age', '3600');

        return $response->setStatusCode(204);
    });
    // Tokens de notificaciones push (FCM) -> API de notificaciones (Config\PushApi)
    $routes->post('fcm-tokens', 'FcmTokenController::create');
    $routes->post('fcm-tokens/delete', 'FcmTokenController::remove');

    // Companies (PK CodCompanies: alfanumérico)
    $routes->get('companies', 'CompanyController::index');
    $routes->get('companies/(:segment)', 'CompanyController::show/$1');
    $routes->post('companies', 'CompanyController::create');
    $routes->put('companies/(:segment)', 'CompanyController::update/$1');
    $routes->patch('companies/(:segment)', 'CompanyController::update/$1');
    $routes->delete('companies/(:segment)', 'CompanyController::delete/$1');

    // Branches (PK CodBranches: alfanumérico)
    $routes->get('branches', 'BranchController::index');
    $routes->get('branches/(:segment)', 'BranchController::show/$1');
    $routes->post('branches', 'BranchController::create');
    $routes->put('branches/(:segment)', 'BranchController::update/$1');
    $routes->patch('branches/(:segment)', 'BranchController::update/$1');
    $routes->delete('branches/(:segment)', 'BranchController::delete/$1');

    // Category (PK IdCategory: numérico)
    $routes->get('categories', 'CategoryController::index');
    $routes->get('categories/(:num)', 'CategoryController::show/$1');
    $routes->post('categories', 'CategoryController::create');
    $routes->put('categories/(:num)', 'CategoryController::update/$1');
    $routes->patch('categories/(:num)', 'CategoryController::update/$1');
    $routes->delete('categories/(:num)', 'CategoryController::delete/$1');

    // SubCategory (PK IdSubCategory: numérico)
    $routes->get('subcategories/category/(:num)', 'SubCategoryController::byCategory/$1');
    $routes->get('subcategories', 'SubCategoryController::index');
    $routes->get('subcategories/(:num)', 'SubCategoryController::show/$1');
    $routes->post('subcategories', 'SubCategoryController::create');
    $routes->put('subcategories/(:num)', 'SubCategoryController::update/$1');
    $routes->patch('subcategories/(:num)', 'SubCategoryController::update/$1');
    $routes->delete('subcategories/(:num)', 'SubCategoryController::delete/$1');

    // Roles (PK Id: numérico)
    $routes->get('roles', 'RoleController::index');
    $routes->get('roles/(:num)', 'RoleController::show/$1');
    $routes->post('roles', 'RoleController::create');
    $routes->put('roles/(:num)', 'RoleController::update/$1');
    $routes->patch('roles/(:num)', 'RoleController::update/$1');
    $routes->delete('roles/(:num)', 'RoleController::delete/$1');

    // TicketForms (PK IdForm: numérico)
    $routes->get('ticket-forms', 'TicketFormController::index');
    $routes->get('ticket-forms/(:num)', 'TicketFormController::show/$1');
    $routes->post('ticket-forms', 'TicketFormController::create');
    $routes->put('ticket-forms/(:num)', 'TicketFormController::update/$1');
    $routes->patch('ticket-forms/(:num)', 'TicketFormController::update/$1');
    $routes->delete('ticket-forms/(:num)', 'TicketFormController::delete/$1');

    // Users (PK IdUser: alfanumérico)
    $routes->get('users', 'UserController::index');
    $routes->get('users/(:segment)', 'UserController::show/$1');
    $routes->post('users', 'UserController::create');
    $routes->put('users/(:segment)', 'UserController::update/$1');
    $routes->patch('users/(:segment)', 'UserController::update/$1');
    $routes->delete('users/(:segment)', 'UserController::delete/$1');

    // Tickets (PK IdTicket: numérico) + sub-recursos
    $routes->get('tickets/(:num)/messages', 'TicketController::messages/$1');
    $routes->post('tickets/(:num)/messages', 'TicketController::addMessage/$1');
    $routes->get('tickets/(:num)/attachments', 'TicketController::attachments/$1');
    $routes->post('tickets/(:num)/attachments', 'TicketController::addAttachment/$1');
    $routes->get('tickets/mine', 'TicketController::mine');
    $routes->get('tickets/(:num)/detalle', 'TicketController::requesterDetail/$1');
    $routes->post('tickets/(:num)/responder', 'TicketController::requesterReply/$1');
    $routes->get('tickets/(:num)/adjuntos/(:num)', 'TicketController::requesterAttachment/$1/$2');
    $routes->get('tickets', 'TicketController::index');
    $routes->get('tickets/(:num)', 'TicketController::show/$1');
    $routes->post('tickets', 'TicketController::create');
    $routes->put('tickets/(:num)', 'TicketController::update/$1');
    $routes->patch('tickets/(:num)', 'TicketController::update/$1');
    $routes->delete('tickets/(:num)', 'TicketController::delete/$1');

    // TicketAttachments (PK AttachmentId: numérico)
    $routes->get('ticket-attachments', 'TicketAttachmentController::index');
    $routes->get('ticket-attachments/(:num)', 'TicketAttachmentController::show/$1');
    $routes->post('ticket-attachments', 'TicketAttachmentController::create');
    $routes->put('ticket-attachments/(:num)', 'TicketAttachmentController::update/$1');
    $routes->patch('ticket-attachments/(:num)', 'TicketAttachmentController::update/$1');
    $routes->delete('ticket-attachments/(:num)', 'TicketAttachmentController::delete/$1');

    // TicketMessages (PK MessageId: numérico)
    $routes->get('ticket-messages', 'TicketMessageController::index');
    $routes->get('ticket-messages/(:num)', 'TicketMessageController::show/$1');
    $routes->post('ticket-messages', 'TicketMessageController::create');
    $routes->put('ticket-messages/(:num)', 'TicketMessageController::update/$1');
    $routes->patch('ticket-messages/(:num)', 'TicketMessageController::update/$1');
    $routes->delete('ticket-messages/(:num)', 'TicketMessageController::delete/$1');
});