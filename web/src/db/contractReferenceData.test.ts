import { describe, expect, it } from "vitest";
import { CONTRACT_FORM_DEFINITIONS, CONTRACT_SPECIALTY_TEMPLATES, ensureContractReferenceData } from "./contractReferenceData";
import { ClintraDatabase } from "./database";
import { seedDatabase } from "./seed";
import { findGeneralFormDefinition } from "./visitForm";

const fresh = () => new ClintraDatabase(`clintra-contract-reference-test-${crypto.randomUUID()}`);

describe("ensureContractReferenceData", () => {
  it("gives a device with none of them the contract rows, with no sync op or audit row", async () => {
    const db = fresh();
    await expect(findGeneralFormDefinition(db)).rejects.toThrow("general_specialty_template_not_found");

    await ensureContractReferenceData(db);

    // Every contract row (general, and since P6 dental and physiotherapy), whatever order the store keeps them in.
    const byId = <T extends { id: string }>(rows: readonly T[]) => [...rows].sort((a, b) => a.id.localeCompare(b.id));
    expect(byId(await db.specialty_templates.toArray())).toEqual(byId(CONTRACT_SPECIALTY_TEMPLATES));
    expect(byId(await db.form_definitions.toArray())).toEqual(byId(CONTRACT_FORM_DEFINITIONS));
    expect((await findGeneralFormDefinition(db)).id).toBe(CONTRACT_FORM_DEFINITIONS[0].id);
    expect(await db.sync_ops.count()).toBe(0);
    expect(await db.audit_log.count()).toBe(0);
  });

  it("leaves rows already present as they are, and runs any number of times", async () => {
    const db = fresh();
    await seedDatabase(db);
    const templates = await db.specialty_templates.toArray();
    const definitions = await db.form_definitions.toArray();

    await ensureContractReferenceData(db);
    const afterOnce = { templates: await db.specialty_templates.toArray(), definitions: await db.form_definitions.toArray() };
    await ensureContractReferenceData(db);

    // The seeded rows stay as they were; the contract's other rows are added once.
    for (const template of templates) {
      expect(await db.specialty_templates.get(template.id)).toEqual(template);
    }
    for (const definition of definitions) {
      expect(await db.form_definitions.get(definition.id)).toEqual(definition);
    }
    expect(await db.specialty_templates.count()).toBe(CONTRACT_SPECIALTY_TEMPLATES.length);
    expect(await db.form_definitions.count()).toBe(CONTRACT_FORM_DEFINITIONS.length);
    expect(await db.specialty_templates.toArray()).toEqual(afterOnce.templates);
    expect(await db.form_definitions.toArray()).toEqual(afterOnce.definitions);
  });

  it("refreshes a stored form definition whose content differs from the contract's (a device from before exam, investigations and pregnancy)", async () => {
    const db = fresh();
    await ensureContractReferenceData(db);
    const [contract] = CONTRACT_FORM_DEFINITIONS;
    await db.form_definitions.put({ ...contract, schema: { fields: [{ key: "complaint", label: "الشكوى الرئيسية" }, { key: "diagnosis", label: "التشخيص" }] } });

    await ensureContractReferenceData(db);

    expect(await db.form_definitions.get(contract.id)).toEqual(contract);
    expect(await db.sync_ops.count()).toBe(0);
  });

  it("matches the rows the demo seed writes", async () => {
    const db = fresh();
    await seedDatabase(db);
    expect(await db.specialty_templates.get(CONTRACT_SPECIALTY_TEMPLATES[0].id)).toEqual(CONTRACT_SPECIALTY_TEMPLATES[0]);
    expect(await db.form_definitions.get(CONTRACT_FORM_DEFINITIONS[0].id)).toEqual(CONTRACT_FORM_DEFINITIONS[0]);
  });
});
