import { spawn, type ChildProcess } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";

// The real API for the live two-device run: PHP's built-in server on the
// Laravel app (what `php artisan serve` starts), on DB_DATABASE=clintra_test
// only, started and stopped by the spec itself so it can take the server
// away mid-run. Never the dev database.

const API_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../../api");
const ADMIN_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../../admin");
export const API_PORT = Number(process.env.LIVE_API_PORT ?? 8000);
export const ADMIN_PORT = Number(process.env.LIVE_ADMIN_PORT ?? 8001);
const API_ORIGIN = `http://127.0.0.1:${API_PORT}`;
// The panel's test-only PANEL_TOTP_KEY (also in both phpunit.xml files and admin/playwright.config.ts);
// the panel and the fixture scripts these specs spawn read admin TOTP seeds with it.
process.env.PANEL_TOTP_KEY = "Y2xpbnRyYSB0ZXN0LW9ubHkgUEFORUxfVE9UUF9LRVk=";
const ENV = { ...process.env, DB_DATABASE: "clintra_test" };

let server: ChildProcess | null = null;
let adminServer: ChildProcess | null = null;

async function adminHealthy(): Promise<boolean> {
  try { return (await fetch(`http://127.0.0.1:${ADMIN_PORT}/panel/sign-in`)).ok; } catch { return false; }
}

export async function startAdmin(): Promise<void> {
  if (adminServer) return;
  if (await adminHealthy()) throw new Error(`port ${ADMIN_PORT} is already serving a panel`);
  adminServer = spawn('php', ['-S', `127.0.0.1:${ADMIN_PORT}`, path.join(ADMIN_DIR, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],
    { cwd: path.join(ADMIN_DIR, 'public'), env: { ...ENV, APP_ENV: 'testing', CLINIC_APP_URL: 'http://localhost:5173' }, stdio: 'ignore', windowsHide: true });
  await waitFor(adminHealthy, 'the panel to answer /panel/sign-in');
}

export async function stopAdmin(): Promise<void> {
  if (!adminServer) return;
  const exited = new Promise((resolve) => adminServer!.once('exit', resolve));
  adminServer.kill();
  await exited;
  adminServer = null;
  await waitFor(async () => !(await adminHealthy()), 'the panel to stop answering');
}

async function isHealthy(): Promise<boolean> {
  try {
    const response = await fetch(`${API_ORIGIN}/api/health`);
    return response.ok;
  } catch {
    return false;
  }
}

async function waitFor(condition: () => Promise<boolean>, what: string, timeoutMs = 20_000): Promise<void> {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    if (await condition()) {
      return;
    }
    await new Promise((resolve) => setTimeout(resolve, 250));
  }
  throw new Error(`timed out waiting for ${what}`);
}

/** Starts the API; refuses when something else already answers on the port. */
export async function startApi(): Promise<void> {
  if (server) {
    return;
  }
  if (await isHealthy()) {
    throw new Error(`port ${API_PORT} is already serving an API — stop that server first; the live run starts its own on clintra_test`);
  }
  server = spawn(
    "php",
    ["-S", `127.0.0.1:${API_PORT}`, path.join(API_DIR, "vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php")],
    { cwd: path.join(API_DIR, "public"), env: ENV, stdio: "ignore" },
  );
  await waitFor(isHealthy, "the API to answer /api/health");
}

/** Stops the API and waits until the port stops answering. */
export async function stopApi(): Promise<void> {
  if (!server) {
    return;
  }
  const exited = new Promise((resolve) => server!.once("exit", resolve));
  server.kill();
  await exited;
  server = null;
  await waitFor(async () => !(await isHealthy()), "the API to stop answering");
}

/**
 * Runs an artisan command on clintra_test, writing each answer only once its
 * prompt has shown — a hidden prompt (the PIN) reads its line straight from
 * the inherited stdin on Windows, so the line must still be in the pipe.
 */
function artisan(args: string[], answers: readonly (readonly [prompt: string, answer: string])[] = []): Promise<string> {
  return new Promise((resolve, reject) => {
    const child = spawn("php", ["artisan", ...args], { cwd: API_DIR, env: ENV });
    let output = "";
    let next = 0;
    let searchFrom = 0;
    const onData = (chunk: Buffer) => {
      output += chunk.toString("utf8");
      while (next < answers.length) {
        const found = output.indexOf(answers[next][0], searchFrom);
        if (found === -1) {
          break;
        }
        searchFrom = found + answers[next][0].length;
        child.stdin.write(`${answers[next][1]}\n`);
        next++;
      }
      if (next === answers.length) {
        child.stdin.end();
      }
    };
    child.stdout.on("data", onData);
    child.stderr.on("data", onData);
    if (answers.length === 0) {
      child.stdin.end();
    }
    child.on("error", reject);
    child.on("exit", (code) => (code === 0 ? resolve(output) : reject(new Error(`artisan ${args[0]} exited ${code}:\n${output}`))));
  });
}

const CODE = /CLT(?:-[A-Z0-9]{4}){4}/;

export interface LiveOrg {
  orgId: string;
  locationId: string;
  clinicName: string;
  ownerName: string;
  ownerPhone: string;
  ownerPin: string;
  /** Provisioned the older way (`--legacy`): nothing enforced, the owner's PIN set by the CLI. */
  legacy: boolean;
  /** The account the owner creates on the clinic's first device (enforced clinics). */
  ownerUsername: string;
  ownerPassword: string;
  /** Whether the owner has created that account yet (liveSupport's openDevice does, on the first device). */
  ownerReady: boolean;
}

/**
 * Provisions a fresh organization for this run (its own owner phone), so no
 * run shares data with another. It starts enforced, as every new clinic does:
 * the owner creates their account on its first device. `legacy` provisions
 * the older way, for the specs that cover clinics from before that.
 */
export async function provisionOrg({ legacy = false }: { legacy?: boolean } = {}): Promise<LiveOrg> {
  const suffix = String(Date.now()).slice(-8);
  const org = {
    // Latin on purpose: on Windows the console layer reads piped answers as
    // the OEM code page, which has no Arabic (README.md here).
    clinicName: `Live Clinic ${suffix.slice(-4)}`,
    ownerName: "Live Owner",
    ownerPhone: `010${suffix}`,
    ownerPin: "2468",
    legacy,
    ownerUsername: "live.owner",
    ownerPassword: "Owner password for this live run",
    ownerReady: legacy,
  };
  const output = await artisan(
    ["clintra:provision", ...(legacy ? ["--legacy"] : [])],
    [
      ["Organization name", org.clinicName],
      ["Location name", "Main branch"],
      ["Location address", "Nile Street, Cairo"],
      ["Location phone", "0222345678"],
      ["full name", org.ownerName],
      ["Doctor's phone", org.ownerPhone],
      ...(legacy ? [["PIN (4 digits)", org.ownerPin], ["Confirm PIN", org.ownerPin]] as [string, string][] : []),
    ],
  );
  const id = (field: string) => output.match(new RegExp(`${field}\\s*\\|\\s*([0-9a-f-]{36})`))?.[1];
  const orgId = id("organization_id");
  const locationId = id("location_id");
  if (!orgId || !locationId) {
    throw new Error(`could not read the provisioned ids:\n${output}`);
  }
  return { ...org, orgId, locationId };
}

/** A fresh activation code for one more device of the organization. */
export async function mintCode(org: LiveOrg, purpose: "device" | "owner-recovery" = "device"): Promise<string> {
  const output = await artisan(["clintra:mint-activation-code", org.orgId, org.locationId, "--purpose", purpose]);
  const code = output.match(CODE)?.[0];
  if (!code) {
    throw new Error(`no activation code in:\n${output}`);
  }
  return code;
}

export async function setOrganizationSuspended(org: LiveOrg, disabled: boolean): Promise<void> {
  await artisan(["clintra:organization-status", org.orgId, disabled ? "disabled" : "enabled", "--reason", "Live test"]);
}

/**
 * Removes live-run organizations, and everything hanging off them, from
 * clintra_test (removeLiveOrgs.php, through the local fixtures role): the
 * given ones, or with none every "Live Clinic …" an earlier run left. The
 * payments of two device series at one location would otherwise stay
 * behind and trip the Pest suite's migration rollback check.
 */
export function removeLiveOrgs(orgIds: readonly string[] = []): Promise<void> {
  return new Promise((resolve, reject) => {
    const child = spawn("php", [path.join(path.dirname(fileURLToPath(import.meta.url)), "removeLiveOrgs.php"), ...orgIds], { cwd: API_DIR, env: ENV });
    let output = "";
    child.stdout.on("data", (chunk: Buffer) => (output += chunk.toString("utf8")));
    child.stderr.on("data", (chunk: Buffer) => (output += chunk.toString("utf8")));
    child.on("error", reject);
    child.on("exit", (code) => (code === 0 ? resolve() : reject(new Error(`removeLiveOrgs exited ${code}:
${output}`))));
  });
}
