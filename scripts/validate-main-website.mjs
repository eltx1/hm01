import { existsSync, lstatSync, readFileSync, readdirSync } from "node:fs";
import { extname, join, relative, resolve } from "node:path";

const root = resolve(process.argv[2] || "website");
const failures = [];
const deploymentConfigPath = resolve("wrangler.website.jsonc");
const deploymentWorkflowPath = resolve(".github/workflows/website-cloudflare-pages.yml");
const workerEntrypointPath = resolve("website-worker.mjs");
const marketing = ["index.html", "ar/index.html", "publishers/index.html", "lord-ai/index.html"];
const required = [
  ...marketing,
  "terms/index.html",
  "privacy/index.html",
  "publisher-terms/index.html",
  "assets/css/style.css",
  "assets/css/ecosystem.css",
  "assets/js/main.js",
  "assets/js/orbit.js",
  "assets/images/horusmedia-emblem-header.png",
  "assets/images/horusmedia-emblem-hero.png",
  "assets/images/horusmedia-social.jpg",
  "favicon.png",
  "robots.txt",
  "site.webmanifest",
  "sitemap.xml",
  "_headers",
];

for (const path of required) {
  if (!existsSync(join(root, path))) failures.push(`Missing required file: ${path}`);
}

if (!existsSync(deploymentConfigPath)) {
  failures.push("Missing Worker static-assets deployment configuration: wrangler.website.jsonc");
} else {
  const deploymentConfig = JSON.parse(readFileSync(deploymentConfigPath, "utf8"));
  if (deploymentConfig.name !== "plain-truth-6412") failures.push("Worker deployment name must be plain-truth-6412");
  if (deploymentConfig.main !== "./website-worker.mjs") failures.push("Worker entrypoint must be ./website-worker.mjs");
  if (deploymentConfig.assets?.directory !== "./website") failures.push("Worker assets directory must be ./website");
  if (deploymentConfig.assets?.binding !== "ASSETS") failures.push("Worker assets binding must be ASSETS");
  if (deploymentConfig.assets?.html_handling !== "auto-trailing-slash") failures.push("Worker HTML routing must use auto-trailing-slash");
  if (deploymentConfig.assets?.not_found_handling !== "none") failures.push("Worker missing assets must return a real 404");
}

if (!existsSync(workerEntrypointPath)) {
  failures.push("Missing main website Worker entrypoint");
} else {
  const workerEntrypoint = readFileSync(workerEntrypointPath, "utf8");
  if (!workerEntrypoint.includes('"/sellers.json"')) failures.push("Worker must route the canonical sellers.json endpoint");
  if (!workerEntrypoint.includes("https://cdn.horusmedia.net/sellers.json")) failures.push("Worker sellers.json target must use the Horus CDN");
  if (!workerEntrypoint.includes("env.ASSETS.fetch(request)")) failures.push("Worker must delegate website requests to the ASSETS binding");
}

if (!existsSync(deploymentWorkflowPath)) {
  failures.push("Missing main website deployment workflow");
} else {
  const deploymentWorkflow = readFileSync(deploymentWorkflowPath, "utf8");
  if (!deploymentWorkflow.includes("cloudflare/wrangler-action@v4")) failures.push("Main website deployment must use Wrangler Action v4");
  if (!deploymentWorkflow.includes("command: deploy --config wrangler.website.jsonc --keep-vars")) failures.push("Main website deployment must target the existing Worker service");
  const probe = readFileSync(resolve("scripts/verify-main-website.sh"), "utf8");
  if (!deploymentWorkflow.includes("run: bash scripts/verify-main-website.sh") ||
      !deploymentWorkflow.includes("run: bash scripts/test-website-probes.sh") ||
      !probe.includes("https://plain-truth-6412.mohamed-wahieed.workers.dev") ||
      !probe.includes("https://horusmedia.net")) failures.push("Verify the deployed Worker and custom domain and test the verification script");
  if (/command:\s+pages deploy\b/.test(deploymentWorkflow)) failures.push("Pages deployment command cannot target a Worker service");
}

function walk(directory) {
  return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
    const path = join(directory, entry.name);
    if (lstatSync(path).isSymbolicLink()) {
      failures.push(`Symlinks are not allowed: ${relative(root, path)}`);
      return [];
    }
    return entry.isDirectory() ? walk(path) : [path];
  });
}

const files = existsSync(root) ? walk(root) : [];
const textExtensions = new Set([".html", ".css", ".js", ".json", ".txt", ".webmanifest", ".xml", ""]);
const texts = files
  .filter((path) => textExtensions.has(extname(path)))
  .map((path) => ({ path, content: readFileSync(path, "utf8") }));

const forbidden = [
  [/__CF\$cv\$params/, "Cloudflare challenge injection"],
  [/BEGIN (?:RSA |OPENSSH |EC )?PRIVATE KEY/, "private key"],
  [/AKIA[0-9A-Z]{16}/, "AWS access key"],
  [/(?:CLOUDFLARE_API_TOKEN|CLOUDFLARE_ACCOUNT_ID)\s*[:=]\s*[^$\s{][^\s]*/i, "Cloudflare credential"],
];

for (const { path, content } of texts) {
  for (const [pattern, label] of forbidden) {
    if (pattern.test(content)) failures.push(`${label} found in ${relative(root, path)}`);
  }
}

const htmlFiles = texts.filter(({ path }) => extname(path) === ".html");
const sitemap = readFileSync(join(root, "sitemap.xml"), "utf8");
const canonicalUrls = new Set();
for (const { path, content } of htmlFiles) {
  const name = relative(root, path).replaceAll("\\", "/");
  const canonical = "https://horusmedia.net/" + name.replace(/index\.html$/, "");
  canonicalUrls.add(canonical);
  if (!/<meta name="viewport"/.test(content)) failures.push(`${name} is missing a viewport declaration`);
  if (!content.includes(`<link rel="canonical" href="${canonical}">`)) failures.push(`${name} is missing its production canonical URL`);
  if (!content.includes(`<meta property="og:url" content="${canonical}">`)) failures.push(`${name} has an incorrect social URL`);
  if (!sitemap.includes(`<loc>${canonical}</loc>`)) failures.push(`${name} is missing from sitemap.xml`);
  if (!/<link rel="stylesheet" href="\/assets\/css\/style\.css(?:\?v=[\w.-]+)?">/.test(content)) failures.push(`${name} is missing the shared stylesheet`);
  if (!/<main\b[^>]*id="main-content"/.test(content)) failures.push(`${name} is missing the accessible main landmark`);
  if (content.match(/<h1\b/g)?.length !== 1) failures.push(`${name} must have a single top-level heading`);

  if (marketing.includes(name)) {
    const data = content.match(/<script type="application\/ld\+json">([\s\S]+?)<\/script>/)?.[1];
    try {
      const schema = JSON.parse(data);
      if (schema["@context"] !== "https://schema.org" || !schema["@graph"].some(node => node.url === canonical)) {
        failures.push(`${name} structured data must identify the canonical page`);
      }
    } catch {
      failures.push(`${name} needs valid JSON-LD`);
    }
  }

  for (const match of content.matchAll(/(?:href|src)="([/#][^"]*)"/g)) {
    const { pathname: target, hash } = new URL(match[1], canonical);
    const candidate = target.endsWith("/") ? join(root, target, "index.html") : join(root, target);
    if (!existsSync(candidate)) failures.push(`${name} references missing local path: ${target}`);
    else if (hash && !readFileSync(candidate, "utf8").includes(`id="${hash.slice(1)}"`)) {
      failures.push(`${name} references missing fragment: ${match[1]}`);
    }
  }
}
for (const [, url] of sitemap.matchAll(/<loc>([^<]+)<\/loc>/g)) {
  if (!canonicalUrls.has(url)) failures.push(`Sitemap contains noncanonical page: ${url}`);
}

const homepage = readFileSync(join(root, "index.html"), "utf8");
for (const value of [
  "https://app.horusmedia.net/register/publisher",
  "https://lordai.net/",
  "/lord-ai/",
  "/publishers/",
  "/terms/",
  "/privacy/",
  "/publisher-terms/",
  "mohamed@horusmedia.net",
  "Horus Media LLC",
  "HORUS MEDIA GROUP LTD",
  "30 N Gould St Ste N",
  "2 Frederick Street, Kings Cross",
]) {
  if (!homepage.includes(value)) failures.push(`Homepage is missing required content: ${value}`);
}

for (const [path, canonical] of [
  ["terms/index.html", "https://horusmedia.net/terms/"],
  ["privacy/index.html", "https://horusmedia.net/privacy/"],
  ["publisher-terms/index.html", "https://horusmedia.net/publisher-terms/"],
]) {
  const content = readFileSync(join(root, path), "utf8");
  if (!content.includes(`Version: 2026-08-22`)) failures.push(`${path} is missing the configured legal version`);
  if (!content.includes(`href="${canonical}"`)) failures.push(`${path} canonical URL is incorrect`);
}

if (failures.length > 0) {
  console.error(failures.map((failure) => `- ${failure}`).join("\n"));
  process.exit(1);
}

console.log(`Validated ${files.length} files for plain-truth-6412.`);
