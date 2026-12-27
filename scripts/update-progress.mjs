import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT = path.resolve(__dirname, '..');
const PROGRESS_PATH = path.join(ROOT, 'docs', 'data', 'progress.json');
const ROUTES_PATH = path.join(ROOT, 'config', 'routes.php');

function readTextIfExists(relPath) {
  const fullPath = path.join(ROOT, relPath);
  if (!fs.existsSync(fullPath)) return null;
  const stat = fs.statSync(fullPath);
  if (!stat.isFile()) return null;
  return fs.readFileSync(fullPath, 'utf8');
}

function listFilesRecursive(dirRel, predicate) {
  const rootDir = path.join(ROOT, dirRel);
  if (!fs.existsSync(rootDir)) return [];
  const results = [];
  const stack = [rootDir];
  while (stack.length > 0) {
    const current = stack.pop();
    const entries = fs.readdirSync(current, { withFileTypes: true });
    for (const entry of entries) {
      const full = path.join(current, entry.name);
      if (entry.isDirectory()) {
        if (entry.name === '.git' || entry.name === 'vendor' || entry.name === 'node_modules') continue;
        stack.push(full);
      } else if (entry.isFile()) {
        const rel = path.relative(ROOT, full).replace(/\\/g, '/');
        if (!predicate || predicate(rel)) results.push(rel);
      }
    }
  }
  return results;
}

function extractRoutes() {
  const content = readTextIfExists('config/routes.php');
  const routes = new Set();
  if (!content) return routes;
  const routeRegex = /\[\s*'(?:GET|POST|PUT|PATCH|DELETE)'\s*,\s*'([^']+)'/g;
  let match;
  while ((match = routeRegex.exec(content)) !== null) {
    routes.add(match[1]);
  }
  return routes;
}

function evaluateTaskDetect(detect, routesSet) {
  let passedChecks = 0;
  let totalChecks = 0;

  if (Array.isArray(detect.files)) {
    for (const rel of detect.files) {
      totalChecks += 1;
      const full = path.join(ROOT, rel);
      if (fs.existsSync(full)) {
        passedChecks += 1;
      }
    }
  }

  if (Array.isArray(detect.routes)) {
    for (const route of detect.routes) {
      totalChecks += 1;
      if (routesSet.has(route)) {
        passedChecks += 1;
      }
    }
  }

  if (Array.isArray(detect.patterns)) {
    for (const pat of detect.patterns) {
      totalChecks += 1;
      const re = new RegExp(pat.regex, pat.flags || '');
      if (pat.file.endsWith('/')) {
        const files = listFilesRecursive(
          pat.file,
          (rel) => rel.endsWith('.php') || rel.endsWith('.sql') || rel.endsWith('.md')
        );
        const matched = files.some((rel) => {
          const text = readTextIfExists(rel);
          return text !== null && re.test(text);
        });
        if (matched) passedChecks += 1;
      } else {
        const text = readTextIfExists(pat.file);
        if (text !== null && re.test(text)) {
          passedChecks += 1;
        }
      }
    }
  }

  if (detect.minFiles && typeof detect.minFiles === 'object') {
    const { dir, suffix = '', count = 1 } = detect.minFiles;
    const target = Math.max(1, Number(count) || 1);
    const matching = listFilesRecursive(dir, (rel) => (suffix ? rel.endsWith(suffix) : true));
    totalChecks += target;
    passedChecks += Math.min(matching.length, target);
  }

  return { passedChecks, totalChecks };
}

function getGitMetadata() {
  const countStr = execFileSync('git', ['rev-list', '--count', 'HEAD'], { cwd: ROOT, encoding: 'utf8' }).trim();
  const totalCommits = Number.parseInt(countStr, 10) || 0;

  const logRaw = execFileSync(
    'git',
    ['log', '-n', '30', '--format=%h\t%aI\t%an\t%s'],
    { cwd: ROOT, encoding: 'utf8' }
  );

  const recentCommits = [];
  for (const line of logRaw.split('\n')) {
    if (!line.trim()) continue;
    const [sha, date, author, ...msgParts] = line.split('\t');
    const message = msgParts.join('\t');
    if (message.startsWith('chore(docs): mise à jour automatique')) continue;
    recentCommits.push({ sha, date, author, message });
    if (recentCommits.length >= 10) break;
  }

  return { totalCommits, recentCommits };
}

function main() {
  const rawJson = fs.readFileSync(PROGRESS_PATH, 'utf8');
  const data = JSON.parse(rawJson);
  const routesSet = extractRoutes();

  let totalWeight = 0;
  let globalEarned = 0;
  const summaryLines = [];

  for (const mod of data.modules || []) {
    totalWeight += mod.weight;
    let sumPct = 0;
    const tasks = mod.tasks || [];

    for (const task of tasks) {
      if (task.detect && task.manual !== true) {
        const { passedChecks, totalChecks } = evaluateTaskDetect(task.detect, routesSet);
        if (totalChecks > 0) {
          if (passedChecks >= totalChecks) {
            task.status = 'done';
            delete task.progress;
          } else if (passedChecks > 0) {
            task.status = 'in_progress';
            task.progress = Math.round((passedChecks / totalChecks) * 100);
          } else {
            task.status = 'todo';
            delete task.progress;
          }
        }
      }

      const tPct =
        task.status === 'done'
          ? 100
          : task.status === 'in_progress'
            ? typeof task.progress === 'number'
              ? Math.min(100, Math.max(0, task.progress))
              : 50
            : 0;
      sumPct += tPct;
    }

    const modPct = tasks.length > 0 ? sumPct / tasks.length : 0;
    const modPts = (modPct / 100) * mod.weight;
    globalEarned += modPts;
    summaryLines.push(`  - ${mod.id}: ${modPct.toFixed(1)}% (${modPts.toFixed(2)}/${mod.weight} pts)`);
  }

  const { totalCommits, recentCommits } = getGitMetadata();
  data.project = data.project || {};
  data.project.totalCommits = totalCommits;
  if (recentCommits.length > 0) {
    data.recentCommits = recentCommits;
    data.project.updatedAt = recentCommits[0].date;
  }

  const nextJson = JSON.stringify(data, null, 2) + '\n';
  if (nextJson !== rawJson) {
    fs.writeFileSync(PROGRESS_PATH, nextJson, 'utf8');
    console.log('docs/data/progress.json mis à jour.');
  } else {
    console.log('docs/data/progress.json déjà à jour (aucune modification).');
  }

  console.log(`Poids total : ${totalWeight} pts | Avancement global : ${globalEarned.toFixed(2)}% | Commits : ${totalCommits}`);
  for (const line of summaryLines) console.log(line);
}

main();
