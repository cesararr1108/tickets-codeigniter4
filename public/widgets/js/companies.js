const { apiGet, toList } = await import("./api.js" + new URL(import.meta.url).search);

/*
 * GET /companies
 * Devuelve: [{ id, name }]
 */
export async function obtenerCompanias(apiUrl) {

    const result = await apiGet(apiUrl, "/companies");

    return toList(result).map(company => ({
        id: company.CodCompanies,
        name: company.Companies ?? "Compañía",
        icon : company.Icon
    }));
}
