# DataLab Watch — Tracker d'avancement

Tableau de bord statique (HTML/CSS/JS) inspiré de PortWatch VI pour suivre en pourcentage ce qui a été réalisé et ce qu'il reste à faire sur le projet **DataLab** (SAÉ S3).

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

## Mettre à jour l'avancement

Toute la configuration et les tâches sont centralisées dans `docs/data/progress.json` :

- **Statut d'une tâche** : `"done"` (100 %), `"in_progress"` (utilise `"progress": 0..100` ou 50 % par défaut), `"todo"` (0 %).
- **Poids des modules** : la somme des champs `"weight"` des modules dans `"modules"` doit faire **100**.
- **Annonce épinglée** : modifier la section `"pinned"` (et archiver l'ancienne dans `"pinned.history"`).
- **Compte à rebours** : renseigner `"project.targetDate"` avec une date ISO (ex. `"2027-01-22T18:00:00+01:00"`) pour basculer automatiquement le compteur en compte à rebours avant la livraison.
