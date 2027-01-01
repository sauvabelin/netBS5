/**
 * PHP drops every form field after the 1000th without an error, so a form with many rows
 * sends them all as JSON in one field. LargePost::unpack() reads it back.
 */
export function packForm(formData) {
    const fields = [...formData];
    new Set(fields.map(([name]) => name)).forEach((name) => formData.delete(name));
    formData.append('_packed', JSON.stringify(fields));
}
