/*
 * Formulario "Incidente - soporte" (hoja del Excel de requerimientos).
 * HTML: templates/incident-form.html
 *
 * Título, descripción ("¿Qué está sucediendo?") y urgencia (prioridad) ya
 * los pide el paso Detalle; diagnóstico, solución y estado los registra TI
 * en el panel.
 */

const { AREAS, ExtraForm, options } = await import("./extra-form.js" + new URL(import.meta.url).search);

export class IncidentForm extends ExtraForm {

    static key = "incidente";
    static title = "Incidente / soporte";
    static template = "incident-form";
    static keywords = ["incidente", "soporte"];

    async templateData(context) {
        return {
            requester: context.requester,
            sede: context.sede,
            phone: context.phone ?? "",
            areaOptions: options(AREAS, context.area)
        };
    }
}
