# API prise de rendez-vous (EDAME)

Fichiers PHP à déployer avec le site statique sur IONOS (`public/api/` à la racine du site).

## Endpoints

- `GET /api/rdv-slots.php` — liste JSON des créneaux libres (fuseau `Europe/Paris`).
- `POST /api/rdv-book.php` — réservation d’un créneau (formulaire de la page `/rendez-vous/`).

## Données (`data/`)

Le dossier `data/` est protégé par `.htaccess` (`Require all denied`). Les fichiers JSON ne sont pas accessibles en HTTP.

| Fichier | Rôle |
|--------|------|
| `bookings.json` | Créé automatiquement à la première réservation. |
| `rate-limit.json` | Limitation simple par IP (anti-spam). |
| `blocked.json` | Dates bloquées (congés). |

### Bloquer des dates (congés)

Éditer `data/blocked.json` sur le serveur (FTP / gestionnaire de fichiers) :

```json
{
  "dates": [
    "2026-08-01",
    "2026-08-15"
  ]
}
```

Format : `YYYY-MM-DD`, fuseau Europe/Paris. Tous les créneaux de la journée sont masqués.

## Configuration

`rdv-config.php` : e-mail de contact (`contact@edame.fr`, comme `src/config.ts`), expéditeur `noreply@edame.fr`, délai minimum 7 jours, fenêtre 8 semaines, tarif premier rendez-vous 38 €.

## Créneaux

- Lundi 9h00–10h30  
- Mardi 18h00–19h30  
- Vendredi 9h00–10h30  
- Premier samedi de chaque mois 9h00–10h30  

Un seul créneau par demi-journée ; réservation réservée aux **nouveaux** bénéficiaires.