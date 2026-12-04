#!/usr/bin/env python3
"""Tests HTTP de l'administration des rendez-vous.

Usage : php -S 127.0.0.1:4199 -t <dist> <router>  puis
        python3 scripts/test-admin-http.py http://127.0.0.1:4199 <fichier-mot-de-passe> <dossier api/data du serveur de test>
Le mot de passe n'est jamais affiché.
"""
import http.cookiejar, json, os, re, sys, time, urllib.error, urllib.parse, urllib.request

BASE, PWFILE, DATA = sys.argv[1].rstrip('/'), sys.argv[2], sys.argv[3]
PW = open(PWFILE).read().strip()
fails = 0


def check(name, cond, extra=''):
    global fails
    print(('PASS ' if cond else 'FAIL ') + name + (' — ' + extra if (extra and not cond) else ''))
    if not cond:
        fails += 1


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


def client():
    jar = http.cookiejar.CookieJar()
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect), jar


def req(op, path, data=None, headers=None):
    url = BASE + path
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    r = urllib.request.Request(url, data=body, headers=headers or {})
    try:
        resp = op.open(r)
    except urllib.error.HTTPError as e:
        resp = e
    return resp.status if hasattr(resp, 'status') else resp.code, resp.headers, resp.read().decode('utf-8', 'replace')


def follow(op, path, data=None):
    st, h, b = req(op, path, data)
    if st in (301, 302, 303):
        st, h, b = req(op, h['Location'])
    return st, h, b


def csrf(html):
    m = re.search(r'name="csrf" value="([a-f0-9]+)"', html)
    return m.group(1) if m else ''


def reset_attempts():
    p = os.path.join(DATA, 'admin-attempts.json')
    if os.path.exists(p):
        os.remove(p)


def slots():
    return json.loads(req(urllib.request.build_opener(), '/api/rdv-slots.php')[2])['slots']


def book(slot_id, name='Test'):
    d = dict(slot_id=slot_id, parent_nom=name, parent_prenom='Alice', enfant_prenom='Léo', enfant_age='6 ans',
             telephone='0612345678', email='famille@example.org', adresse_domicile='1 rue Test, Lille',
             motif='Besoin d’aide', nouveau_beneficiaire='1', rgpd_consent='1', form_started_at=str(int(time.time()) - 60))
    return req(urllib.request.build_opener(), '/api/rdv-book.php', d)


def set_blocked(obj):
    json.dump(obj, open(os.path.join(DATA, 'blocked.json'), 'w'))


reset_attempts()
set_blocked({'dates': []})
for f in ('bookings.json', 'rate-limit.json'):
    p = os.path.join(DATA, f)
    if os.path.exists(p):
        os.remove(p)

# --- connexion
op, jar = client()
st, h, html = req(op, '/api/rdv-admin.php')
check('page de connexion 200', st == 200 and 'Se connecter' in html)
check('noindex (en-tête + meta)', 'noindex' in h.get('X-Robots-Tag', '') and 'name="robots" content="noindex' in html)
check('Cache-Control no-store', 'no-store' in h.get('Cache-Control', ''))
sc = h.get('Set-Cookie', '')
check('cookie HttpOnly + SameSite=Strict', 'HttpOnly' in sc and 'SameSite=Strict' in sc, sc)
st2, h2, _ = req(client()[0], '/api/rdv-admin.php', headers={'X-Forwarded-Proto': 'https'})
check('cookie Secure derrière HTTPS', 'secure' in h2.get('Set-Cookie', '').lower(), h2.get('Set-Cookie', ''))
tok = csrf(html)
_r = req(client()[0], '/admin/'); check('/admin/ (réécriture ou routeur) sert la page', _r[0] == 200 and 'Se connecter' in _r[2])
check('données non listées dans la page de login', 'bookings' not in html)

st, _, _ = req(op, '/api/rdv-admin.php', {'action': 'login', 'password': PW})
check('login sans CSRF → 403', st == 403)
st, h, _ = req(op, '/api/rdv-admin.php', {'action': 'login', 'password': 'faux', 'csrf': tok})
check('mauvais mot de passe → redirection', st == 303)
st, h, html = req(op, h['Location'])
check('message d’erreur mot de passe', 'Mot de passe incorrect' in html)
tok = csrf(html)
st, h, _ = req(op, '/api/rdv-admin.php', {'action': 'login', 'password': PW, 'csrf': tok})
check('bon mot de passe → redirection', st == 303)
st, h, html = req(op, h['Location'])
check('tableau de bord affiché', st == 200 and 'Rendez-vous à venir' in html and 'Déconnexion' in html)
tok = csrf(html)

# --- CSRF
st, _, _ = req(op, '/api/rdv-admin.php', {'action': 'block_day', 'date': '2027-01-04'})
check('POST connecté sans CSRF → 403', st == 403)
st, _, _ = req(op, '/api/rdv-admin.php', {'action': 'block_day', 'date': '2027-01-04', 'csrf': 'deadbeef'})
check('POST avec mauvais CSRF → 403', st == 403)
check('rien n’a été bloqué', json.load(open(os.path.join(DATA, 'blocked.json'))).get('dates') == [])


def post(action, **kw):
    global tok
    kw.update(action=action, csrf=tok)
    st, h, b = req(op, '/api/rdv-admin.php', kw)
    html = ''
    if st == 303:
        st2, h2, html = req(op, h['Location'])
        tok = csrf(html) or tok
    return st, html


all_slots = slots()
check('créneaux publics disponibles', len(all_slots) >= 6)
S = all_slots[0]['id']
S2 = next(s for s in all_slots if s['date'] != all_slots[0]['date'])

# --- blocage d'un créneau précis
st, html = post('block_slot', slot_id=S)
check('blocage créneau confirmé', 'Créneau bloqué' in html)
check('rdv-slots ne propose plus le créneau bloqué', S not in [s['id'] for s in slots()])
check('autres créneaux du même jour/autres jours intacts', S2['id'] in [s['id'] for s in slots()])
st, _, body = book(S)
check('rdv-book refuse le créneau bloqué (409 slot_unavailable)', st == 409 and json.loads(body)['error'] == 'slot_unavailable', body)
check('blocked.json garde les dates + blocked_slots', 'blocked_slots' in json.load(open(os.path.join(DATA, 'blocked.json'))))
st, html = post('unblock_slot', slot_id=S)
check('déblocage créneau', 'Créneau débloqué' in html and S in [s['id'] for s in slots()])

# --- journée entière
day = all_slots[0]['date']
st, html = post('block_day', date=day)
check('blocage journée', 'Journée bloquée' in html)
check('rdv-slots exclut la journée', day not in [s['date'] for s in slots()])
st, _, body = book(S)
check('rdv-book refuse la journée bloquée (409)', st == 409 and json.loads(body)['error'] == 'slot_unavailable', body)
st, html = post('unblock_day', date=day)
check('déblocage journée', day in [s['date'] for s in slots()])

# --- période
d0, d1 = all_slots[0]['date'], all_slots[3]['date']
st, html = post('block_range', **{'from': d0, 'to': d1, 'note': 'Congés test'})
check('blocage période', 'Période bloquée' in html and 'Congés test' in html)
rest = [s['date'] for s in slots()]
check('rdv-slots exclut toute la période', not any(d0 <= d <= d1 for d in rest))
st, _, body = book(S)
check('rdv-book refuse la période (409)', st == 409, body)
st, html = post('block_range', **{'from': d1, 'to': d0})
check('période inversée refusée', 'Période invalide' in html)
rid = re.search(r'name="range_id" value="([a-f0-9]+)"', html or req(op, '/api/rdv-admin.php')[2]).group(1)
st, html = post('unblock_range', range_id=rid)
check('déblocage période', any(d0 <= d <= d1 for d in [s['date'] for s in slots()]))

# --- compatibilité blocked.json ancien format
set_blocked({'dates': [day]})
check('ancien blocked.json (dates) pris en compte', day not in [s['date'] for s in slots()])
set_blocked([day])
check('ancien blocked.json (liste) pris en compte', day not in [s['date'] for s in slots()])
st, html = req(op, '/api/rdv-admin.php')[0], req(op, '/api/rdv-admin.php')[2]
check('ancien format affiché dans les blocages', 'Journée :' in html)
set_blocked({'dates': []})

# --- réservation en ligne puis annulation par l'admin
open('/tmp/mails.txt', 'w').close()
st, _, body = book(S, 'Dupont')
check('réservation en ligne OK', st == 200, body)
check('créneau réservé retiré de rdv-slots', S not in [s['id'] for s in slots()])
html = req(op, '/api/rdv-admin.php')[2]
check('RDV listé (nom, tél, e-mail, adresse, message, nouveau bénéficiaire)',
      all(x in html for x in ['Alice Dupont', '0612345678', 'famille@example.org', '1 rue Test, Lille', 'Besoin d’aide', 'Nouveau bénéficiaire']))
bid = re.search(r'\?annuler=([a-f0-9]+)', html).group(1)
st, _, conf = req(op, '/api/rdv-admin.php?annuler=' + bid)
check('page de confirmation d’annulation', 'Oui, annuler ce rendez-vous' in conf and 'Prévenir la famille' in conf)
check('bloquer un créneau réservé refusé', 'déjà réservé' in post('block_slot', slot_id=S)[1])
open('/tmp/mails.txt', 'w').close()
st, html = post('cancel', booking_id=bid, notify_family='1')
time.sleep(0.5)
mails = open('/tmp/mails.txt').read()
check('annulation admin confirmée', 'Rendez-vous annulé' in html and 'La famille a été prévenue' in html, html[:0])
check('e-mail d’annulation à la famille', 'To: famille@example.org' in mails or 'famille@example.org' in mails and 'Nous vous informons' in mails)
check('e-mail d’annulation à Delphine', 'contact@edame.fr' in mails and 'Annulation d’un rendez-vous depuis l’administration' in mails)
check('créneau libéré (rdv-slots)', S in [s['id'] for s in slots()])
st, _, body = book(S, 'Martin')
check('créneau annulé de nouveau réservable (correctif)', st == 200, body)
bid2 = re.search(r'\?annuler=([a-f0-9]+)', req(op, '/api/rdv-admin.php')[2]).group(1)

# --- annulation par la famille (lien) toujours OK
sys.path.insert(0, '.')
bk = json.load(open(os.path.join(DATA, 'bookings.json')))['bookings']
b2 = [b for b in bk if b['id'] == bid2][0]
open('/tmp/mails.txt', 'w').close()
r = os.popen('cd %s/.. && php -r \'require "rdv-common.php"; echo rdv_cancel_url("%s","%s");\'' % (DATA, b2['id'], b2['slot_id'])).read().strip()
tokq = r.split('token=')[1]
st, _, page = req(client()[0], '/api/rdv-cancel.php?token=' + tokq)
check('lien d’annulation famille fonctionne', 'bien été annulé' in page)
time.sleep(0.4)
check('e-mail à Delphine (annulation famille)', 'Annulation en ligne d’un rendez-vous' in open('/tmp/mails.txt').read())

# --- ajout manuel
st, html = post('manual_booking', slot_id=S, nom='Durand', prenom='Marie', telephone='0699999999', email='', adresse='5 rue du Test', note='Appel du 4/12')
check('ajout manuel confirmé', 'Rendez-vous ajouté' in html)
check('créneau manuel retiré de rdv-slots', S not in [s['id'] for s in slots()])
st, _, body = book(S)
check('rdv-book refuse le créneau pris par téléphone (409)', st == 409, body)
html = req(op, '/api/rdv-admin.php')[2]
check('RDV manuel listé', 'Marie Durand' in html and 'Ajouté par vous' in html)
st, html = post('manual_booking', slot_id=S, nom='Autre')
check('double ajout manuel refusé', 'plus disponible' in html)

# --- accès aux données
check('data/.htaccess (Require all denied) conservé', os.path.exists(os.path.join(DATA, '.htaccess')))
check('admin-auth.php ne produit aucune sortie si appelé directement', req(client()[0], '/api/data/admin-auth.php')[2].strip() == '')

# --- déconnexion
st, html = post('logout')
st, _, html = req(op, '/api/rdv-admin.php')
check('après déconnexion : page de connexion', 'Se connecter' in html and 'Rendez-vous à venir' not in html)
st, _, _ = req(op, '/api/rdv-admin.php', {'action': 'cancel', 'booking_id': bid2})
check('action sans session → 403', st == 403)

# --- limitation des tentatives
reset_attempts()
op2, _ = client()
html = req(op2, '/api/rdv-admin.php')[2]
t2 = csrf(html)
for i in range(5):
    req(op2, '/api/rdv-admin.php', {'action': 'login', 'password': 'faux%d' % i, 'csrf': t2})
st, h, _ = req(op2, '/api/rdv-admin.php', {'action': 'login', 'password': PW, 'csrf': t2})
html = req(op2, h['Location'])[2]
check('après 5 échecs : bon mot de passe refusé (verrouillage)', 'Trop de tentatives' in html)
check('verrouillage : pas de session ouverte', 'Rendez-vous à venir' not in req(op2, '/api/rdv-admin.php')[2])
reset_attempts()

print('\nRésultat : %s' % ('TOUS LES TESTS PASSENT' if fails == 0 else '%d ÉCHEC(S)' % fails))
sys.exit(1 if fails else 0)
