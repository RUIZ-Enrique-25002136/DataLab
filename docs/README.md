# DataLab Watch — Tracker d'avancement

Tableau de bord statique (HTML/CSS/JS) inspiré de PortWatch VI pour suivre en pourcentage ce qui a été réalisé et ce qu'il reste à faire sur le projet **DataLab** (SAÉ S3).

## Mise à jour automatique (GitHub Actions)

Le workflow [.github/workflows/update-progress.yml](../.github/workflows/update-progress.yml) exécute automatiquement `scripts/update-progress.mjs` à chaque `push` sur `main` :

- Il vérifie la présence des fichiers, routes (`config/routes.php`), tables SQL et motifs définis dans les règles `"detect"` de `docs/data/progress.json`.
- Il met à jour `project.totalCommits`, `project.updatedAt` et `recentCommits` depuis l'historique Git.
- Si `docs/data/progress.json` change, le bot commit et pousse automatiquement la mise à jour sur `main`.

Pour recalculer localement sur n'importe quelle branche :

```bash
node scripts/update-progress.mjs
```

## Aperçu en local

Le tableau de bord charge `data/progress.json` via `fetch()`, il doit donc être servi par un serveur HTTP local (pas ouvert directement en `file://`) :

```bash
php -S localhost:8080 -t docs
```

ou avec Python :

```bash
python3 -m http.server 8080 -d docs
```

Puis ouvrir http://localhost:8080.

## Déploiement sur GitHub Pages

1. Aller dans **Settings → Pages** du dépôt GitHub.
2. Dans **Build and deployment**, choisir **Deploy from a branch**.
3. Sélectionner la branche `main` et le dossier **`/docs`**, puis enregistrer.

## Mettre à jour manuellement

Toute la configuration et les tâches sont centralisées dans `docs/data/progress.json` :

- **Statut d'une tâche** : `"done"` (100 %), `"in_progress"` (utilise `"progress": 0..100` ou 50 % par défaut), `"todo"` (0 %).
- **Forcer un statut manuel** : ajouter `"manual": true` sur une tâche pour empêcher `scripts/update-progress.mjs` de l'écraser.
- **Poids des modules** : la somme des champs `"weight"` des modules dans `"modules"` doit faire **100**.
- **Annonce épinglée** : modifier la section `"pinned"` (et archiver l'ancienne dans `"pinned.history"`).
- **Compte à rebours** : renseigner `"project.targetDate"` avec une date ISO (ex. `"2027-01-22T18:00:00+01:00"`) pour basculer automatiquement le compteur en compte à rebours avant la livraison.
