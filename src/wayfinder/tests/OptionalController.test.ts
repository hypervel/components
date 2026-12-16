import { describe, expect, it, test } from "vite-plus/test";
import {
    manyOptional,
    optional,
    requiredWithOptional,
    root,
} from "./.generated/actions/Hypervel/Tests/Wayfinder/Fixtures/Controllers/OptionalController";
import { setUrlDefaults } from "./.generated/wayfinder";

describe("root", () => {
    test("url", () => {
        expect(root.url()).toBe("/");
        expect(root.url({ locale: "en" })).toBe("/en");
        expect(root.url(undefined, { query: { page: 2 } })).toBe("/?page=2");
    });
});

describe("optional", async () => {
    test("url", () => {
        expect(optional.url()).toBe("/optional");
        expect(optional.url(undefined)).toBe("/optional");
        expect(optional.url({})).toBe("/optional");
        expect(optional.url({ parameter: undefined })).toBe("/optional");
        expect(optional.url([])).toBe("/optional");
        expect(optional.url([undefined])).toBe("/optional");
        expect(optional.url("xxxx")).toBe("/optional/xxxx");
        expect(optional.url(["xxxx"])).toBe("/optional/xxxx");
        expect(optional.url({ parameter: "xxxx" })).toBe("/optional/xxxx");
    });

    test("url applies runtime URL defaults for omitted, explicit undefined, and bare null arguments while preserving explicit falsy and null field/tuple values", () => {
        setUrlDefaults({ parameter: "fallback" });

        try {
            expect(optional.url()).toBe("/optional/fallback");
            expect(optional.url(undefined)).toBe("/optional/fallback");
            expect(optional.url(null)).toBe("/optional/fallback");
            expect(optional.url({})).toBe("/optional/fallback");
            expect(optional.url({ parameter: undefined })).toBe(
                "/optional/fallback",
            );
            expect(optional.url([])).toBe("/optional/fallback");
            expect(optional.url([undefined])).toBe("/optional/fallback");

            expect(optional.url(0)).toBe("/optional/0");
            expect(optional.url([0])).toBe("/optional/0");
            expect(optional.url({ parameter: 0 })).toBe("/optional/0");
            expect(optional.url(false)).toBe("/optional/0");
            expect(optional.url([false])).toBe("/optional/0");
            expect(optional.url({ parameter: false })).toBe("/optional/0");
            expect(optional.url("")).toBe("/optional");
            expect(optional.url([""])).toBe("/optional");
            expect(optional.url({ parameter: "" })).toBe("/optional");
            expect(optional.url([null])).toBe("/optional");
            expect(optional.url({ parameter: null })).toBe("/optional");
        } finally {
            setUrlDefaults({});
        }
    });

    test("definition", () => {
        expect(optional.definition.url).toBe("/optional/{parameter?}");
    });
});

describe("manyOptional", async () => {
    test("url", () => {
        expect(manyOptional.url()).toBe("/many-optional");
        expect(manyOptional.url({ one: "1" })).toBe("/many-optional/1");
        expect(manyOptional.url({ one: "1", two: "2" })).toBe(
            "/many-optional/1/2",
        );
        expect(manyOptional.url({ one: "1", two: "2", three: "3" })).toBe(
            "/many-optional/1/2/3",
        );
    });

    test("url supports falsy optional values", () => {
        expect(manyOptional.url({ one: 0, two: 2 })).toBe("/many-optional/0/2");
        expect(manyOptional.url({ one: 0 })).toBe("/many-optional/0");
        expect(manyOptional.url({ one: false, two: true })).toBe(
            "/many-optional/0/1",
        );
        expect(manyOptional.url([0, false, ""])).toBe("/many-optional/0/0");
        expect(manyOptional.url([])).toBe("/many-optional");
    });

    test("url supports null omission values", () => {
        expect(optional.url(null)).toBe("/optional");
        expect(optional.url({ parameter: null })).toBe("/optional");
        expect(optional.url([null])).toBe("/optional");
        expect(manyOptional.url({ one: "1", two: undefined })).toBe(
            "/many-optional/1",
        );
        expect(manyOptional.url(["1", undefined])).toBe("/many-optional/1");
        expect(manyOptional.url({ one: "1", two: null })).toBe(
            "/many-optional/1",
        );
        expect(manyOptional.url(["1", null])).toBe("/many-optional/1");
        expect(requiredWithOptional.url(["required", null])).toBe(
            "/required-with-optional/required",
        );
    });

    it("throws an error when passing optional parameters with missing optional parameters before", () => {
        expect(() => manyOptional.url({ two: "2" })).toThrow();
        expect(() => manyOptional.url({ three: "3" })).toThrow();
        expect(() => manyOptional.url({ two: "2", three: "3" })).toThrow();
    });

    test("definition", () => {
        expect(manyOptional.definition.url).toBe(
            "/many-optional/{one?}/{two?}/{three?}",
        );
    });
});

describe("requiredWithOptional", () => {
    test("url", () => {
        expect(requiredWithOptional.url(["required"])).toBe(
            "/required-with-optional/required",
        );
        expect(requiredWithOptional.url(["required", "one"])).toBe(
            "/required-with-optional/required/one",
        );
        expect(requiredWithOptional.url(["required", 0, false])).toBe(
            "/required-with-optional/required/0/0",
        );
    });

    test("url applies runtime URL defaults for omitted and explicit undefined trailing values", () => {
        setUrlDefaults({ one: "default-one" });

        try {
            expect(requiredWithOptional.url(["required"])).toBe(
                "/required-with-optional/required/default-one",
            );
            expect(requiredWithOptional.url(["required", undefined])).toBe(
                "/required-with-optional/required/default-one",
            );
            expect(
                requiredWithOptional.url({
                    required: "required",
                    one: undefined,
                }),
            ).toBe("/required-with-optional/required/default-one");
            expect(requiredWithOptional.url(["required", 0])).toBe(
                "/required-with-optional/required/0",
            );
            expect(requiredWithOptional.url(["required", false])).toBe(
                "/required-with-optional/required/0",
            );
            expect(requiredWithOptional.url(["required", null])).toBe(
                "/required-with-optional/required",
            );
        } finally {
            setUrlDefaults({});
        }
    });
});
