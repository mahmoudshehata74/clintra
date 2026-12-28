import { describe, expect, it } from "vitest";
import cases from "../../../contract/turn-cases.json";
import { computeTurn, type TurnInput } from "./turn";

// contract/turn-cases.json: the same table the API's TurnCalculatorTest runs.
describe("computeTurn", () => {
  it("has at least 40 shared cases", () => {
    expect(cases.cases.length).toBeGreaterThanOrEqual(40);
  });

  it.each(cases.cases.map((entry) => [entry.name, entry] as const))("%s", (_name, entry) => {
    expect(computeTurn(entry.input as TurnInput)).toEqual(entry.expected);
  });
});
