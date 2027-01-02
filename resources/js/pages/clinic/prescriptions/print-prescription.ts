const fields = {
    medicine_name_snapshot: "Medication", strength: "Strength", dose: "Dose", route: "Route",
    frequency: "Frequency", duration: "Duration", quantity: "Quantity", quantity_unit: "Dispensing unit", instructions: "Instructions",
};

export type Issued = {
    prescription_no: string;
    patient_id: number;
    dentist_id: number;
    signed_by: number;
    signed_at: string;
    prescribed_at: string;
    authored_locale_code: string | null;
    items: Partial<Record<keyof typeof fields, string>>[];
};

// Use a separate document populated only by the authorized print response.
export function printPrescription(data: Issued, t: (key: string) => string, direction: string) {
    const frame = document.createElement("iframe");
    frame.setAttribute("aria-hidden", "true");
    frame.style.cssText = "position:fixed;inset:0;width:0;height:0;border:0";
    frame.title = t("Print prescription");
    document.body.appendChild(frame);
    try {
        const target = frame.contentWindow;
        if (!target || !data.items.length) throw new Error("Could not complete the prescription request.");
        const doc = target.document;
        doc.documentElement.dir = direction;
        function line(label: string, value: string, heading = false) {
            const el = doc.createElement(heading ? "h2" : "p");
            const text = doc.createElement("bdi");
            text.textContent = value;
            text.style.whiteSpace = "pre-wrap";
            el.append(t(label) + " ", text);
            doc.body.appendChild(el);
        }
        line("Prescription number", data.prescription_no, true);
        line("Patient", "#" + data.patient_id);
        line("Prescriber", "#" + data.dentist_id);
        line("Prescribed at", data.prescribed_at + " UTC");
        line("Signed by", "#" + data.signed_by);
        line("Signed at", data.signed_at + " UTC");
        if (data.authored_locale_code) line("Authored language", data.authored_locale_code);
        for (const item of data.items) {
            for (const key of Object.keys(fields) as (keyof typeof fields)[]) {
                const value = item[key];
                if (value) line(fields[key], value, key === "medicine_name_snapshot");
            }
        }
        target.print();
    } finally {
        frame.remove();
    }
}
