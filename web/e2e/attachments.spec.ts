import { expect, test, type Locator, type Page } from "@playwright/test";
import { demoPicture } from "../src/domain/pngImage";
import { attachmentStrings as A } from "../src/screens/patient/strings";
import {
  ASSISTANT_NAME,
  closeSheet,
  DEV_SEED_PINS,
  karimInRoom,
  openVisitSheet,
  OWNER_NAME,
  OWNER_PIN,
  readStore,
  reloadAs,
  syncSettled,
} from "./support";

// Screen 29 (docs/design-phase-2-4.md's P7): a patient's attachments, added
// from the visit offline, waiting for the connection, then opened in the
// viewer; the front desk adds one and sees its title, kind and date only.

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };
const DESK = { name: ASSISTANT_NAME, pin: DEV_SEED_PINS.assistant };

type StoredBlob = { id: string; state: string; size: number };
type StoredAttachment = { id: string; title: string; kind: string; mime: string; size_bytes: number; width: number | null };

/** Opens كريم's مرفقات from the visit's own button. */
async function openAttachments(page: Page): Promise<Locator> {
  const workspace = await openVisitSheet(page);
  await workspace.getByRole("button", { name: A.visitButton, exact: true }).click();
  const panel = page.getByRole("region", { name: `${A.headingPrefix} كريم فتحي`, exact: true });
  await expect(panel).toBeVisible();
  return panel;
}

async function attach(page: Page, panel: Locator, title: string, kind: string, bytes: Uint8Array, name = "photo.png", mimeType = "image/png") {
  await panel.locator(`input[type=file][aria-label="${A.pickFile}"]`).setInputFiles({ name, mimeType, buffer: Buffer.from(bytes) });
  const sheet = page.getByRole("dialog").filter({ has: page.getByRole("heading", { name: A.newTitle, exact: true }) });
  await sheet.getByRole("group", { name: A.kindLabel, exact: true }).getByRole("button", { name: kind, exact: true }).click();
  await sheet.getByLabel(A.titleLabel, { exact: true }).fill(title);
  await expect(sheet.getByRole("button", { name: A.save, exact: true })).toBeEnabled();
  await sheet.getByRole("button", { name: A.save, exact: true }).click();
  await expect(sheet).toHaveCount(0);
}

test("the doctor attaches an x-ray offline, it waits and then goes up, and after a reload it opens in the viewer", async ({ page }) => {
  await karimInRoom(page);
  const panel = await openAttachments(page);
  await page.context().setOffline(true);
  // A large picture: redrawn to at most 2600 px on its longest side for an x-ray, as a JPEG.
  await attach(page, panel, "أشعة ركبة", A.kindXray, demoPicture(3000, 1500));
  await expect(panel.getByRole("button", { name: `أشعة ركبة · ${A.kindXray}`, exact: true })).toBeVisible();
  const [row] = (await readStore<StoredAttachment>(page, "attachments")).filter((attachment) => attachment.title === "أشعة ركبة");
  expect(row).toMatchObject({ kind: "xray", mime: "image/jpeg", width: 2600 });
  await page.context().setOffline(false);

  await syncSettled(page);
  // Uploaded after its row was accepted (the demo's server keeps the bytes in the page).
  await expect.poll(async () => (await readStore<StoredBlob>(page, "attachment_blobs")).find((blob) => blob.id === `${row.id}:file`)?.state).toBe("uploaded");
  await expect(panel.getByText(A.waiting, { exact: true })).toHaveCount(0);

  await reloadAs(page, OWNER);
  const again = await openAttachments(page);
  await again.getByRole("button", { name: `أشعة ركبة · ${A.kindXray}`, exact: true }).click();
  const viewer = page.getByRole("dialog").filter({ has: page.getByRole("heading", { name: "أشعة ركبة", exact: true }) });
  await expect(viewer.getByRole("img", { name: "أشعة ركبة", exact: true })).toBeVisible();
  await viewer.getByRole("button", { name: A.zoomIn, exact: true }).click();
  await expect(viewer.getByRole("button", { name: A.zoomOut, exact: true })).toBeEnabled();
});

test("a file that is neither a picture nor a PDF is refused with its line, and nothing is saved", async ({ page }) => {
  await karimInRoom(page);
  const panel = await openAttachments(page);
  await panel.locator(`input[type=file][aria-label="${A.pickFile}"]`).setInputFiles({ name: "notes.gif", mimeType: "image/gif", buffer: Buffer.from("GIF89a....") });
  const sheet = page.getByRole("dialog").filter({ has: page.getByRole("heading", { name: A.newTitle, exact: true }) });
  await expect(sheet.getByRole("alert")).toHaveText(A.errorUnsupported);
  await expect(sheet.getByRole("button", { name: A.save, exact: true })).toBeDisabled();
  await closeSheet(sheet);
  const karim = (await readStore<{ id: string; full_name: string }>(page, "patients")).find((patient) => patient.full_name === "كريم فتحي")!;
  expect((await readStore<{ patient_id: string }>(page, "attachments")).filter((row) => row.patient_id === karim.id)).toHaveLength(0);
});

test("the front desk adds one and sees its title, kind and date, never the picture", async ({ page }) => {
  await karimInRoom(page, DESK);
  const panel = await openAttachments(page);
  await attach(page, panel, "تقرير المستشفى", A.kindReport, demoPicture(400, 300));
  // A card, not a button: the front desk opens no content, and no thumbnail is fetched.
  await expect(panel.getByText("تقرير المستشفى", { exact: true })).toBeVisible();
  await expect(panel.getByRole("button", { name: `تقرير المستشفى · ${A.kindReport}`, exact: true })).toHaveCount(0);
  await expect(panel.getByRole("img")).toHaveCount(0);
  await expect(panel.getByText(A.photoPlaceholder, { exact: true })).toBeVisible();
});
