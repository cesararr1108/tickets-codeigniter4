/*
 * Formulario "Requerimiento" (hoja del Excel de requerimientos).
 * HTML: templates/requirement-form.html
 *
 * El bloque "Usuario beneficiario" cambia según la subcategoría:
 *   Biométrico               -> nombre, cédula, cargo
 *   Creación de usuario ADG  -> identificación, nombres, apellidos, correo,
 *                               celular, rol y (opcional) si ya está en SAP
 *   Creación de usuario SAP  -> identificación, nombres, apellidos, correo,
 *                               celular, rol
 *   Otras                    -> usuario beneficiario (texto)
 */

const { AREAS, ExtraForm, loadUsers, normalize, options } = await import("./extra-form.js" + new URL(import.meta.url).search);

const IMPACTOS = [
    "Un usuario",
    "Varios usuarios",
    "Un área",
    "Toda la sede",
    "Toda la empresa"
];

export class RequirementForm extends ExtraForm {

    static key = "requerimiento";
    static title = "Requerimiento";
    static template = "requirement-form";
    static keywords = ["requerimiento"];

    async templateData(context) {

        const users = await loadUsers(this.apiUrl);

        // Fecha local de hoy (no UTC) para "Fecha requerida".
        const now = new Date();
        const today = [
            now.getFullYear(),
            String(now.getMonth() + 1).padStart(2, "0"),
            String(now.getDate()).padStart(2, "0")
        ].join("-");

        return {
            requester: context.requester,
            sede: context.sede,
            phone: context.phone ?? "",
            today,
            areaOptions: options(AREAS, context.area),
            impactoOptions: options(IMPACTOS),
            userOptions: options(users)
        };
    }

    variantFor(subcategory) {

        const name = normalize(subcategory?.name);

        if (name.includes("biometr")) return "biometrico";
        if (name.includes("adg")) return "usuario-adg";
        if (name.includes("sap")) return "usuario-sap";

        return "default";
    }
}
