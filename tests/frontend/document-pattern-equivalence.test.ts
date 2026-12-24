import { describe, expect, it } from "vitest";
import fixture from "../fixtures/document-patterns.json";

// The server keeps patterns inside a safe subset that means the same in PHP and JavaScript.
// The JavaScript form is new RegExp('^(?:' + pattern + ')$', 'u'); see App\Support\SafeDocumentPattern::toPhp().
describe("identity document patterns", () => {
    for (const item of fixture.safe) {
        it(`behaves the same as the server for ${item.pattern}`, () => {
            const regex = new RegExp(`^(?:${item.pattern})$`, "u");

            for (const value of item.matches) {
                expect(regex.test(value)).toBe(true);
            }

            for (const value of item.misses) {
                expect(regex.test(value)).toBe(false);
            }
        });
    }
});
