(() => {
  'use strict';

  const THEME_STORAGE_KEY = 'datalab-tracker-theme';
  const COMMITS_CACHE_KEY = 'datalab-tracker-commits-v1';
  const COMMITS_TTL_MS = 10 * 60 * 1000;

  const state = {
    data: null,
    computed: null,
    statusFilter: 'all',
    tagFilter: 'all',
    sortBy: 'progress_desc',
    expandedIds: new Set(),
    allExpanded: false,
    timerInterval: null,
  };

  /* =========================================================
     Helpers & Pure Calculations
     ========================================================= */
  function clamp(num, min, max) {
    return Math.min(Math.max(num, min), max);
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function safeHttpUrl(rawUrl) {
    if (!rawUrl) return '#';
    try {
      const parsed = new URL(String(rawUrl), window.location.href);
      return parsed.protocol === 'http:' || parsed.protocol === 'https:' ? parsed.href : '#';
    } catch {
      return '#';
    }
  }

  function formatFr(num, decimals = 1) {
    return Number(num).toLocaleString('fr-FR', {
      minimumFractionDigits: decimals,
      maximumFractionDigits: decimals,
    });
  }

  function formatShortDate(iso) {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return String(iso);
    return d.toLocaleDateString('fr-FR', {
      day: 'numeric',
      month: 'short',
      year: 'numeric',
    });
  }

  function computeTaskProgress(task) {
    if (task.status === 'done') return 100;
    if (task.status === 'in_progress') {
      return typeof task.progress === 'number' ? clamp(task.progress, 0, 100) : 50;
    }
    return 0;
  }

  function computeModuleStats(mod) {
    const tasks = Array.isArray(mod.tasks) ? mod.tasks : [];
    const totalCount = tasks.length;
    if (totalCount === 0) {
      return {
        ...mod,
        pct: 0,
        earnedPts: 0,
        remainingPts: mod.weight,
        doneCount: 0,
        inProgressCount: 0,
        todoCount: 0,
        totalCount: 0,
        status: 'todo',
      };
    }

    let sumPct = 0;
    let doneCount = 0;
    let inProgressCount = 0;
    let todoCount = 0;

    for (const t of tasks) {
      const p = computeTaskProgress(t);
      sumPct += p;
      if (t.status === 'done') doneCount += 1;
      else if (t.status === 'in_progress') inProgressCount += 1;
      else todoCount += 1;
    }

    const pct = sumPct / totalCount;
    const earnedPts = (pct / 100) * mod.weight;
    const remainingPts = Math.max(0, mod.weight - earnedPts);

    let status = 'in_progress';
    if (pct >= 99.95) status = 'done';
    else if (pct <= 0.05) status = 'todo';

    return {
      ...mod,
      pct,
      earnedPts,
      remainingPts,
      doneCount,
      inProgressCount,
      todoCount,
      totalCount,
      status,
    };
  }

  function getVerdict(pct) {
    if (pct >= 95) return 'Prêt pour les TP.';
    if (pct >= 75) return 'Bientôt prêt.';
    if (pct >= 50) return 'À mi-parcours.';
    if (pct >= 25) return 'En construction.';
    return 'Amorce en cours.';
  }

  function computeGlobalStats(data) {
    const modules = (data.modules || []).map(computeModuleStats);
    const totalPts = modules.reduce((acc, m) => acc + m.weight, 0) || 100;
    const earnedPts = modules.reduce((acc, m) => acc + m.earnedPts, 0);
    const pct = clamp((earnedPts / totalPts) * 100, 0, 100);
    const remainingPct = Math.max(0, 100 - pct);

    let doneTasks = 0;
    let inProgressTasks = 0;
    let todoTasks = 0;
    let totalTasks = 0;

    for (const m of modules) {
      doneTasks += m.doneCount;
      inProgressTasks += m.inProgressCount;
      todoTasks += m.todoCount;
      totalTasks += m.totalCount;
    }

    const modById = new Map(modules.map((m) => [m.id, m]));
    const milestones = (data.milestones || []).map((ms) => {
      const target = modById.get(ms.moduleId);
      const reached = target ? target.pct >= (ms.threshold ?? 60) : pct >= ms.pct;
      return { ...ms, reached };
    });

    let furthestMilestone = 'Démarrage';
    let nextMilestone = null;
    for (const ms of milestones) {
      if (ms.reached) {
        furthestMilestone = ms.label;
      } else if (!nextMilestone) {
        nextMilestone = ms;
      }
    }

    const pillars = (data.pillars || []).map((p) => {
      let pEarned = 0;
      let pMax = 0;
      for (const id of p.moduleIds || []) {
        const m = modById.get(id);
        if (m) {
          pEarned += m.earnedPts;
          pMax += m.weight;
        }
      }
      const pPct = pMax > 0 ? (pEarned / pMax) * 100 : 0;
      return { ...p, earnedPts: pEarned, maxPts: pMax, pct: pPct };
    });

    return {
      modules,
      pct,
      remainingPct,
      earnedPts,
      totalPts,
      doneTasks,
      inProgressTasks,
      todoTasks,
      totalTasks,
      verdict: getVerdict(pct),
      milestones,
      furthestMilestone,
      nextMilestone,
      pillars,
    };
  }

  /* =========================================================
     Theme Switcher
     ========================================================= */
  function initTheme() {
    let saved = 'system';
    try {
      saved = localStorage.getItem(THEME_STORAGE_KEY) || 'system';
    } catch {
      // Ignore storage access errors in restricted/private mode
    }
    applyTheme(saved);

    const toggleBtn = document.getElementById('theme-toggle-btn');
    const dropdown = document.getElementById('theme-dropdown');
    if (!toggleBtn || !dropdown) return;

    toggleBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      const isHidden = dropdown.hasAttribute('hidden');
      if (isHidden) {
        dropdown.removeAttribute('hidden');
        toggleBtn.setAttribute('aria-expanded', 'true');
      } else {
        dropdown.setAttribute('hidden', '');
        toggleBtn.setAttribute('aria-expanded', 'false');
      }
    });

    dropdown.querySelectorAll('button[data-theme-value]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const value = btn.dataset.themeValue || 'system';
        applyTheme(value);
        try {
          localStorage.setItem(THEME_STORAGE_KEY, value);
        } catch {
          // Ignore storage access errors
        }
        dropdown.setAttribute('hidden', '');
        toggleBtn.setAttribute('aria-expanded', 'false');
      });
    });

    document.addEventListener('click', (e) => {
      if (!dropdown.hasAttribute('hidden') && !dropdown.contains(e.target) && e.target !== toggleBtn) {
        dropdown.setAttribute('hidden', '');
        toggleBtn.setAttribute('aria-expanded', 'false');
      }
    });

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && !dropdown.hasAttribute('hidden')) {
        dropdown.setAttribute('hidden', '');
        toggleBtn.setAttribute('aria-expanded', 'false');
      }
    });
  }

  function applyTheme(theme) {
    document.documentElement.dataset.theme = theme;
    const dropdown = document.getElementById('theme-dropdown');
    if (!dropdown) return;
    dropdown.querySelectorAll('button[data-theme-value]').forEach((btn) => {
      btn.setAttribute('aria-checked', btn.dataset.themeValue === theme ? 'true' : 'false');
    });
  }

  /* =========================================================
     Live Timer (Elapsed since startedAt or Countdown)
     ========================================================= */
  function startTimer(project) {
    if (state.timerInterval) clearInterval(state.timerInterval);

    const labelEl = document.getElementById('timer-label');
    const captionEl = document.getElementById('timer-caption');
    const dEl = document.getElementById('t-days');
    const hEl = document.getElementById('t-hours');
    const mEl = document.getElementById('t-mins');
    const sEl = document.getElementById('t-secs');
    if (!dEl || !hEl || !mEl || !sEl) return;

    const hasTarget = Boolean(project.targetDate);
    const refTime = new Date(hasTarget ? project.targetDate : project.startedAt).getTime();

    if (labelEl) {
      labelEl.textContent = hasTarget ? 'TEMPS RESTANT AVANT LIVRAISON' : 'PROJET LANCÉ DEPUIS';
    }
    if (captionEl) {
      const dateStr = formatShortDate(hasTarget ? project.targetDate : project.startedAt);
      const prefix = hasTarget ? `Objectif fixé au ${dateStr}` : `Initial commit le ${dateStr}`;
      captionEl.innerHTML = `${escapeHtml(prefix)} · <strong id="timer-commits">${escapeHtml(project.totalCommits ?? 0)}</strong> commits sur le dépôt`;
    }

    const tick = () => {
      const now = Date.now();
      const diffMs = hasTarget ? Math.max(0, refTime - now) : Math.max(0, now - refTime);
      const totalSec = Math.floor(diffMs / 1000);
      const days = Math.floor(totalSec / 86400);
      const hours = Math.floor((totalSec % 86400) / 3600);
      const mins = Math.floor((totalSec % 3600) / 60);
      const secs = totalSec % 60;

      dEl.textContent = String(days).padStart(2, '0');
      hEl.textContent = String(hours).padStart(2, '0');
      mEl.textContent = String(mins).padStart(2, '0');
      sEl.textContent = String(secs).padStart(2, '0');
    };

    tick();
    state.timerInterval = setInterval(tick, 1000);
  }

  /* =========================================================
     Rendering Sections
     ========================================================= */
  function renderHeroAndOverall(data, stats) {
    const p = data.project || {};
    const repoUrl = p.repo ? `https://github.com/${p.repo}` : '#';

    const setText = (id, value) => {
      const el = document.getElementById(id);
      if (el) el.textContent = value;
    };

    setText('brand-accent', p.brandAccent || 'WATCH');
    setText('freshness-text', `MÀJ ${formatShortDate(p.updatedAt)}`);
    setText('hero-question', p.question || 'DataLab est-il prêt pour les TP ?');
    setText('hero-verdict', stats.verdict);
    setText('hero-description', p.description || '');
    setText('hero-tasks-ratio', `${stats.doneTasks} / ${stats.totalTasks} tâches terminées`);
    setText('hero-done-pct', `${formatFr(stats.pct, 1)}%`);
    setText('hero-remaining-pct', `${formatFr(stats.remainingPct, 1)}%`);

    if (p.ecoIndex) {
      setText('hero-eco-badge', `EcoIndex ${p.ecoIndex.grade} · ${formatFr(p.ecoIndex.score, 2)}`);
    }

    const linkUpdates = [
      ['nav-live-link', p.siteUrl],
      ['hero-site-link', p.siteUrl],
      ['nav-github-link', repoUrl],
      ['hero-github-link', repoUrl],
      ['hero-figma-link', p.figmaUrl],
    ];
    for (const [id, href] of linkUpdates) {
      const el = document.getElementById(id);
      if (el && href) el.href = safeHttpUrl(href);
    }

    const splitBar = document.getElementById('hero-split-bar');
    if (splitBar) {
      requestAnimationFrame(() => {
        splitBar.style.width = `${stats.pct.toFixed(1)}%`;
      });
    }

    // Pinned card
    const pinned = data.pinned || {};
    setText('pinned-date', formatShortDate(pinned.date));
    setText('pinned-author', pinned.author || 'Équipe DataLab');
    setText('pinned-subbadge', pinned.badge || 'Sprint actuel');
    setText('pinned-title', pinned.title || '');
    setText('pinned-body', pinned.body || '');

    // Overall card
    const roundedPct = Math.round(stats.pct);
    setText('overall-pct', `${roundedPct}%`);
    setText('overall-exact', `${formatFr(stats.pct, 1)}% accompli · ${formatFr(stats.remainingPct, 1)}% restant`);
    setText(
      'overall-next',
      stats.nextMilestone
        ? `Prochain jalon : ${stats.nextMilestone.label} (${stats.nextMilestone.threshold}% du module)`
        : 'Tous les jalons principaux sont atteints !'
    );
    setText('kpi-milestone', stats.furthestMilestone);
    setText('kpi-tasks-done', `${stats.doneTasks} / ${stats.totalTasks}`);
    setText('kpi-remaining', `${formatFr(stats.remainingPct, 1)}%`);

    // Mega track & segments
    const megaTrack = document.getElementById('mega-track');
    if (megaTrack) megaTrack.setAttribute('aria-valuenow', String(roundedPct));

    document.querySelectorAll('#mega-segments .mega-seg').forEach((seg, idx) => {
      const startPct = idx * 6;
      const segFillPct = clamp(((stats.pct - startPct) / 6) * 100, 0, 100);
      const fillEl = seg.querySelector('.mega-seg-fill');
      if (fillEl) {
        requestAnimationFrame(() => {
          fillEl.style.width = `${segFillPct.toFixed(1)}%`;
        });
      }
    });

    const megaFill = document.getElementById('mega-fill');
    if (megaFill) {
      // Continuous bar covers 30% to 100% (70% of track width)
      const contPct = clamp(((stats.pct - 30) / 70) * 100, 0, 100);
      requestAnimationFrame(() => {
        megaFill.style.width = `${contPct.toFixed(1)}%`;
      });
    }

    // Floating module markers (grouped when sharing close positions to avoid overlap)
    const markersEl = document.getElementById('mega-markers');
    if (markersEl) {
      const sortedMods = [...stats.modules].sort((a, b) => a.pct - b.pct);
      const clusters = [];
      for (const m of sortedMods) {
        const pos = clamp(m.pct, 3, 97);
        const last = clusters[clusters.length - 1];
        if (last && Math.abs(last.pos - pos) < 8) {
          last.items.push(m);
        } else {
          clusters.push({ pos, items: [m] });
        }
      }

      markersEl.innerHTML = clusters
        .map((c, idx) => {
          let label;
          if (c.items.length === 1) {
            label = `${c.items[0].shortLabel} · ${Math.round(c.items[0].pct)}%`;
          } else {
            const allSame = c.items.every((i) => Math.round(i.pct) === Math.round(c.items[0].pct));
            label = allSame
              ? `${c.items.map((i) => i.shortLabel).join(' / ')} · ${Math.round(c.items[0].pct)}%`
              : c.items.map((i) => `${i.shortLabel} ${Math.round(i.pct)}%`).join(' / ');
          }
          const delay = (idx * 0.35).toFixed(2);
          return `
            <div class="mega-marker" style="left: ${c.pos.toFixed(1)}%; animation-delay: ${delay}s;">
              <span class="mega-marker-badge">${escapeHtml(label)}</span>
              <span class="mega-marker-stem"></span>
            </div>
          `;
        })
        .join('');
    }

    // Milestones legend
    const milestonesEl = document.getElementById('mega-milestones');
    if (milestonesEl) {
      const itemsHtml = stats.milestones
        .map(
          (ms) => `
          <div class="milestone-item ${ms.reached ? 'reached' : ''}">
            <span class="milestone-dot"></span>
            <span>${ms.pct}% ${escapeHtml(ms.label)}</span>
          </div>
        `
        )
        .join('');
      const finalHtml = `
        <div class="milestone-item ${stats.pct >= 99.9 ? 'reached' : ''}">
          <span class="milestone-dot"></span>
          <span>100% Prêt</span>
        </div>
      `;
      milestonesEl.innerHTML = itemsHtml + finalHtml;
    }

    // Pillars footer
    const pillarsEl = document.getElementById('pillars-grid');
    if (pillarsEl) {
      pillarsEl.innerHTML = stats.pillars
        .map(
          (pl) => `
          <div class="pillar-card">
            <div class="pillar-top">
              <span>${escapeHtml(pl.label)}</span>
              <span class="pillar-pts">${formatFr(pl.earnedPts, 1)} / ${pl.maxPts} pts</span>
            </div>
            <div class="pillar-track">
              <div class="pillar-fill ${escapeHtml(pl.color)}" style="width: ${pl.pct.toFixed(1)}%"></div>
            </div>
          </div>
        `
        )
        .join('');
    }

    // Footer team
    if (Array.isArray(p.team) && p.team.length > 0) {
      setText('footer-team', `Équipe : ${p.team.join(', ')}.`);
    }
  }

  function getFilteredAndSortedModules() {
    if (!state.computed) return [];
    let list = [...state.computed.modules];

    if (state.statusFilter !== 'all') {
      list = list.filter((m) => m.status === state.statusFilter);
    }
    if (state.tagFilter !== 'all') {
      list = list.filter((m) => Array.isArray(m.tags) && m.tags.includes(state.tagFilter));
    }

    list.sort((a, b) => {
      switch (state.sortBy) {
        case 'remaining_desc':
          return b.remainingPts - a.remainingPts || a.order - b.order;
        case 'weight_desc':
          return b.weight - a.weight || a.order - b.order;
        case 'order_asc':
          return a.order - b.order;
        case 'progress_desc':
        default:
          return b.pct - a.pct || b.weight - a.weight || a.order - b.order;
      }
    });

    return list;
  }

  function statusLabel(status) {
    if (status === 'done') return 'Terminé';
    if (status === 'in_progress') return 'En cours';
    return 'À faire';
  }

  function renderTaskItem(task) {
    const icon = task.status === 'done' ? '✓' : task.status === 'in_progress' ? '◐' : '○';
    const pctText =
      task.status === 'in_progress' ? `<span class="task-pct-badge">${computeTaskProgress(task)}%</span>` : '';
    const refHtml = task.ref ? `<span class="task-ref">${escapeHtml(task.ref)}</span>` : '';

    return `
      <li class="task-item">
        <div class="task-main">
          <span class="task-icon ${escapeHtml(task.status)}" aria-hidden="true">${icon}</span>
          <div>
            <span>${escapeHtml(task.label)}</span>
            ${refHtml}
          </div>
        </div>
        ${pctText}
      </li>
    `;
  }

  function renderModules() {
    const container = document.getElementById('modules-list');
    if (!container) return;

    const modules = getFilteredAndSortedModules();
    if (modules.length === 0) {
      container.innerHTML = `
        <div class="surface-card">
          <p class="muted-text" style="margin:0; text-align:center;">Aucun module ne correspond aux filtres sélectionnés.</p>
        </div>
      `;
      return;
    }

    container.innerHTML = modules
      .map((m, idx) => {
        const isExpanded = state.expandedIds.has(m.id);
        const doneAndProgress = m.tasks.filter((t) => t.status === 'done' || t.status === 'in_progress');
        const todoTasks = m.tasks.filter((t) => t.status === 'todo');

        const donePct = m.totalCount ? (m.doneCount / m.totalCount) * 100 : 0;
        const progPct = m.totalCount ? (m.inProgressCount / m.totalCount) * 100 : 0;
        const todoPct = m.totalCount ? (m.todoCount / m.totalCount) * 100 : 0;

        return `
          <article class="module-card" data-module-id="${escapeHtml(m.id)}">
            <div class="module-head">
              <div class="module-title-block">
                <span class="module-rank">#${idx + 1}</span>
                <div>
                  <h3 class="module-title">${escapeHtml(m.title)}</h3>
                  <p class="module-summary">${escapeHtml(m.summary)}</p>
                  <div class="module-tags">
                    ${(m.tags || []).map((t) => `<span class="tag-pill">${escapeHtml(t)}</span>`).join('')}
                  </div>
                </div>
              </div>

              <div class="module-score-block">
                <div class="module-pct-row">
                  <span class="module-pct grad-lab-text">${formatFr(m.pct, 0)}%</span>
                  <span class="status-badge status-${escapeHtml(m.status)}">${statusLabel(m.status)}</span>
                </div>
                <span class="module-pts">+${formatFr(m.earnedPts, 1)} / ${m.weight} pts · reste ${formatFr(m.remainingPts, 1)} pts</span>
              </div>
            </div>

            <div class="bar-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${Math.round(m.pct)}" aria-label="${escapeHtml(m.title)}">
              <div class="bar-fill" style="width: ${m.pct.toFixed(1)}%"></div>
            </div>

            <div class="module-subtracks">
              <div class="subtrack">
                <div class="subtrack-top"><span>Terminées</span><strong>${m.doneCount} / ${m.totalCount}</strong></div>
                <div class="subtrack-bar"><div class="subtrack-fill done" style="width: ${donePct.toFixed(1)}%"></div></div>
              </div>
              <div class="subtrack">
                <div class="subtrack-top"><span>En cours</span><strong>${m.inProgressCount} / ${m.totalCount}</strong></div>
                <div class="subtrack-bar"><div class="subtrack-fill progress" style="width: ${progPct.toFixed(1)}%"></div></div>
              </div>
              <div class="subtrack">
                <div class="subtrack-top"><span>À faire</span><strong>${m.todoCount} / ${m.totalCount}</strong></div>
                <div class="subtrack-bar"><div class="subtrack-fill todo" style="width: ${todoPct.toFixed(1)}%"></div></div>
              </div>
            </div>

            <div class="module-actions">
              <span class="muted-text" style="margin:0; font-size:0.8rem;">
                ${m.totalCount} tâches · poids ${m.weight}% du projet
              </span>
              <button type="button" class="drawer-toggle-btn" data-toggle-module="${escapeHtml(m.id)}" aria-expanded="${isExpanded ? 'true' : 'false'}">
                ${isExpanded ? 'Masquer les détails ▲' : 'Détails & tâches ▼'}
              </button>
            </div>

            <div class="module-drawer" ${isExpanded ? '' : 'hidden'}>
              <div class="drawer-col">
                <div class="drawer-col-title done">Ce qui est fait / en cours (${doneAndProgress.length})</div>
                ${
                  doneAndProgress.length > 0
                    ? `<ul class="task-list">${doneAndProgress.map(renderTaskItem).join('')}</ul>`
                    : '<p class="muted-text" style="margin:0;">Aucune tâche démarrée pour le moment.</p>'
                }
              </div>
              <div class="drawer-col">
                <div class="drawer-col-title todo">Ce qu'il reste à faire (${todoTasks.length})</div>
                ${
                  todoTasks.length > 0
                    ? `<ul class="task-list">${todoTasks.map(renderTaskItem).join('')}</ul>`
                    : '<p class="muted-text" style="margin:0;">Module 100 % complété !</p>'
                }
              </div>
            </div>
          </article>
        `;
      })
      .join('');

    container.querySelectorAll('button[data-toggle-module]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = btn.dataset.toggleModule;
        if (!id) return;
        if (state.expandedIds.has(id)) state.expandedIds.delete(id);
        else state.expandedIds.add(id);
        renderModules();
      });
    });
  }

  function renderPerspectives(data) {
    const container = document.getElementById('perspectives-bento');
    if (!container) return;
    const list = data.perspectives || [];
    const featured = list.find((p) => p.featured) || list[0];
    const others = list.filter((p) => p !== featured);

    const cardHtml = (item, isFeatured) => `
      <article class="persp-card ${isFeatured ? 'featured' : ''}">
        <div>
          <span class="persp-eyebrow">${isFeatured ? 'À LA UNE · ' : ''}${escapeHtml(item.category)}</span>
          <h3>${escapeHtml(item.title)}</h3>
          <p>${escapeHtml(item.description)}</p>
        </div>
        <div class="persp-meta">
          <span>${escapeHtml(item.ref)}</span>
          <span>Bonus futur</span>
        </div>
      </article>
    `;

    container.innerHTML = `
      ${featured ? cardHtml(featured, true) : ''}
      <div class="persp-right-grid">
        ${others.map((o) => cardHtml(o, false)).join('')}
      </div>
    `;
  }

  function renderMethodology(stats) {
    const listEl = document.getElementById('weights-list');
    if (!listEl) return;
    const ordered = [...stats.modules].sort((a, b) => a.order - b.order);
    listEl.innerHTML = ordered
      .map(
        (m) => `
        <div class="weight-row">
          <div>
            <strong>${escapeHtml(m.title)}</strong>
            <div style="font-size:0.78rem; color:var(--muted);">${m.doneCount}/${m.totalCount} tâches terminées</div>
          </div>
          <span class="weight-pts">${m.weight} pts</span>
        </div>
      `
      )
      .join('');
  }

  function renderCommits(commits, repo, isLive) {
    const strip = document.getElementById('commits-strip');
    const badge = document.getElementById('commits-source-badge');
    if (!strip) return;

    if (badge) {
      badge.textContent = isLive ? 'GitHub live' : 'Snapshot local';
      badge.classList.toggle('live', Boolean(isLive));
    }

    strip.innerHTML = (commits || [])
      .map((c) => {
        const shortSha = String(c.sha || '').slice(0, 7);
        const rawUrl = c.url || (repo ? `https://github.com/${repo}/commit/${shortSha}` : '#');
        const url = safeHttpUrl(rawUrl);
        return `
          <a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer" class="commit-card">
            <div>
              <div class="commit-top">
                <span class="commit-sha">${escapeHtml(shortSha)}</span>
                <span>${escapeHtml(formatShortDate(c.date))}</span>
              </div>
              <p class="commit-msg" style="margin-top:8px;">${escapeHtml(c.message)}</p>
            </div>
            <span class="commit-author">${escapeHtml(c.author)}</span>
          </a>
        `;
      })
      .join('');
  }

  async function loadCommits(data) {
    const repo = data.project?.repo;
    const fallback = data.recentCommits || [];
    if (!repo) {
      renderCommits(fallback, '', false);
      return;
    }

    try {
      const cachedRaw = sessionStorage.getItem(COMMITS_CACHE_KEY);
      if (cachedRaw) {
        const cached = JSON.parse(cachedRaw);
        if (cached && Date.now() - cached.ts < COMMITS_TTL_MS && Array.isArray(cached.commits)) {
          renderCommits(cached.commits, repo, true);
          return;
        }
      }
    } catch {
      // Ignore sessionStorage errors
    }

    renderCommits(fallback, repo, false);

    try {
      const ctrl = new AbortController();
      const timeoutId = setTimeout(() => ctrl.abort(), 4000);
      const resp = await fetch(`https://api.github.com/repos/${repo}/commits?per_page=10`, {
        signal: ctrl.signal,
        headers: { Accept: 'application/vnd.github+json' },
      });
      clearTimeout(timeoutId);
      if (!resp.ok) return;

      const json = await resp.json();
      if (!Array.isArray(json) || json.length === 0) return;

      const liveCommits = json.map((item) => ({
        sha: String(item.sha || '').slice(0, 7),
        date: item.commit?.author?.date || '',
        author: item.commit?.author?.name || item.author?.login || 'Contributeur',
        message: String(item.commit?.message || '').split('\n')[0],
        url: item.html_url || '',
      }));

      try {
        sessionStorage.setItem(COMMITS_CACHE_KEY, JSON.stringify({ ts: Date.now(), commits: liveCommits }));
      } catch {
        // Ignore quota errors
      }
      renderCommits(liveCommits, repo, true);

      const latestDate = liveCommits[0]?.date;
      if (latestDate) {
        const freshEl = document.getElementById('freshness-text');
        const updatedMs = new Date(data.project?.updatedAt || 0).getTime();
        const latestMs = new Date(latestDate).getTime();
        if (freshEl && !Number.isNaN(latestMs) && latestMs > updatedMs) {
          freshEl.textContent = `MÀJ ${formatShortDate(latestDate)}`;
        }
      }
    } catch {
      // Network error or timeout: keep fallback snapshot silently
    }
  }

  /* =========================================================
     Interactive Controls & Modals
     ========================================================= */
  function bindControls() {
    document.querySelectorAll('#status-filters .chip').forEach((btn) => {
      btn.addEventListener('click', () => {
        document.querySelectorAll('#status-filters .chip').forEach((b) => b.classList.remove('active'));
        btn.classList.add('active');
        state.statusFilter = btn.dataset.status || 'all';
        renderModules();
      });
    });

    document.querySelectorAll('#tag-filters .chip').forEach((btn) => {
      btn.addEventListener('click', () => {
        document.querySelectorAll('#tag-filters .chip').forEach((b) => b.classList.remove('active'));
        btn.classList.add('active');
        state.tagFilter = btn.dataset.tag || 'all';
        renderModules();
      });
    });

    const sortSelect = document.getElementById('sort-select');
    if (sortSelect) {
      sortSelect.addEventListener('change', () => {
        state.sortBy = sortSelect.value;
        renderModules();
      });
    }

    const toggleAllBtn = document.getElementById('toggle-all-btn');
    if (toggleAllBtn) {
      toggleAllBtn.addEventListener('click', () => {
        if (!state.computed) return;
        state.allExpanded = !state.allExpanded;
        if (state.allExpanded) {
          state.computed.modules.forEach((m) => state.expandedIds.add(m.id));
          toggleAllBtn.textContent = 'Tout replier';
        } else {
          state.expandedIds.clear();
          toggleAllBtn.textContent = 'Tout déplier';
        }
        renderModules();
      });
    }

    const strip = document.getElementById('commits-strip');
    const prevBtn = document.getElementById('commits-prev');
    const nextBtn = document.getElementById('commits-next');
    if (strip && prevBtn && nextBtn) {
      prevBtn.addEventListener('click', () => strip.scrollBy({ left: -300, behavior: 'smooth' }));
      nextBtn.addEventListener('click', () => strip.scrollBy({ left: 300, behavior: 'smooth' }));
    }

    // History modal
    const modal = document.getElementById('history-modal');
    const openBtn = document.getElementById('open-history-btn');
    const closeBtn = document.getElementById('close-history-btn');
    const listEl = document.getElementById('history-modal-list');

    if (modal && openBtn && closeBtn && listEl) {
      openBtn.addEventListener('click', () => {
        const history = state.data?.pinned?.history || [];
        listEl.innerHTML = history
          .map(
            (h) => `
            <div class="history-item">
              <div class="history-item-top">
                <span>${escapeHtml(h.badge || '')} · ${escapeHtml(h.author || '')}</span>
                <span>${escapeHtml(formatShortDate(h.date))}</span>
              </div>
              <h3>${escapeHtml(h.title)}</h3>
              <p>${escapeHtml(h.body)}</p>
            </div>
          `
          )
          .join('');
        modal.showModal();
      });

      closeBtn.addEventListener('click', () => modal.close());
      modal.addEventListener('click', (e) => {
        if (e.target === modal) modal.close();
      });
    }
  }

  /* =========================================================
     Bootstrap
     ========================================================= */
  async function init() {
    initTheme();
    bindControls();

    try {
      const resp = await fetch('./data/progress.json', { cache: 'no-cache' });
      if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
      const data = await resp.json();

      state.data = data;
      state.computed = computeGlobalStats(data);

      startTimer(data.project || {});
      renderHeroAndOverall(data, state.computed);
      renderModules();
      renderPerspectives(data);
      renderMethodology(state.computed);
      loadCommits(data);
    } catch {
      const banner = document.getElementById('load-error-banner');
      if (banner) banner.removeAttribute('hidden');
    }
  }

  document.addEventListener('DOMContentLoaded', init);
})();
