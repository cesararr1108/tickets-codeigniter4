const { apiGet, apiPost, apiUpload, toList } = await import("./api.js" + new URL(import.meta.url).search);

/*
 * POST /tickets
 * data puede incluir Description, SenderName, FormKey y Answers
 * ([{ key, label, value }]); el backend guarda todo junto.
 * Si hay archivos se envía como multipart/form-data (files[]).
 */
export async function crearTicket(apiUrl, data, files = []) {

    const list = (Array.isArray(files) ? files : [files]).filter(Boolean);

    if (!list.length) {
        return await apiPost(apiUrl, "/tickets", data);
    }

    const formData = new FormData();

    Object.entries(data).forEach(([key, value]) => {
        formData.append(
            key,
            typeof value === "object" && value !== null ? JSON.stringify(value) : value ?? ""
        );
    });

    list.forEach(file => formData.append("files[]", file));

    return await apiUpload(apiUrl, "/tickets", formData);
}

/*
 * POST /tickets/{id}/messages
 * Guarda la descripción como primer mensaje del ticket.
 */
export async function agregarMensaje(apiUrl, ticketId, senderName, message) {

    return await apiPost(
        apiUrl,
        "/tickets/" + encodeURIComponent(ticketId) + "/messages",
        {
            SenderType: "cliente",
            SenderName: senderName,
            Message: message
        }
    );
}

/*
 * GET /tickets
 * Devuelve: [{ id, title, status, priority }]
 */
export async function obtenerTickets(apiUrl) {

    const result = await apiGet(apiUrl, "/tickets");

    return toList(result).map(ticket => ({
        id: ticket.IdTicket ?? ticket.id ?? "",
        title: ticket.Subject ?? ticket.title ?? "Ticket",
        status: ticket.Status ?? ticket.status ?? "abierto",
        priority: ticket.Priority ?? ticket.priority ?? ""
    }));
}
