/*
 * Funciones genéricas para comunicarse con CodeIgniter.
 */

// ==========================================
// HEADERS GENERALES
// ==========================================
function getHeaders() {
    // Las credenciales las inyecta el anfitrión en los data-* del <script>
    // tickets.js (data-api-token / data-api-key): este archivo es público,
    // cualquiera puede descargarlo — no debe contener secretos.
    const s = document.querySelector('script[src*="widgets/tickets.js"]');
    return {
        "Accept": "application/json",
        "Authorization": "Bearer " + (s?.dataset.apiToken || ""),
        "X-Api-Key": s?.dataset.apiKey || ""
    };
}

function buildUrl(apiUrl, endpoint) {
    return apiUrl.replace(/\/$/, "") + endpoint;
}

// ==========================================
// RESPUESTA
// Si CodeIgniter devuelve errores de validación
// ({ messages: { campo: "..." } }) se muestran al usuario.
// ==========================================
async function handleResponse(response) {

    const body = await response.json().catch(() => null);

    if (!response.ok) {

        const messages = body?.messages
            ? Object.values(body.messages).join(" ")
            : "";

        throw new Error(
            messages || body?.message || `Error HTTP ${response.status}`
        );
    }

    return body;
}


// ==========================================
// GET
// ==========================================
export async function apiGet(apiUrl, endpoint) {

    const response = await fetch(buildUrl(apiUrl, endpoint), {
        method: "GET",
        headers: getHeaders()
    });

    return handleResponse(response);
}


// ==========================================
// GET de un archivo (adjuntos): devuelve un Blob
// ==========================================
export async function apiBlob(apiUrl, endpoint) {

    const response = await fetch(buildUrl(apiUrl, endpoint), {
        method: "GET",
        headers: getHeaders()
    });

    if (!response.ok) {
        const body = await response.json().catch(() => null);
        throw new Error(body?.message || `Error HTTP ${response.status}`);
    }

    return response.blob();
}


// ==========================================
// POST
// ==========================================
export async function apiPost(apiUrl, endpoint, body) {

    const response = await fetch(buildUrl(apiUrl, endpoint), {
        method: "POST",
        headers: {
            ...getHeaders(),
            "Content-Type": "application/json"
        },
        body: JSON.stringify(body)
    });

    return handleResponse(response);
}


// ==========================================
// UPLOAD
// ==========================================
export async function apiUpload(apiUrl, endpoint, formData) {

    const response = await fetch(buildUrl(apiUrl, endpoint), {
        method: "POST",
        headers: getHeaders(),
        body: formData
    });

    return handleResponse(response);
}


// ==========================================
// NORMALIZA RESPUESTAS ( [..] o { data: [..] } )
// ==========================================
export function toList(result) {

    if (Array.isArray(result)) {
        return result;
    }

    if (result && Array.isArray(result.data)) {
        return result.data;
    }

    return [];
}
