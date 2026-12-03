# Integration optionnelle Numelib / Teable

Ce repertoire contient exclusivement **l'adaptateur Numelib**. Ce n'est ni le coeur
de Solaccess, ni un framework universel de frontends. L'intranet Numelib et le
portail utilisateur Teable ne font **pas** partie de ce depot open source.

## Frontiere d'architecture

- **Solaccess Core** (`src/Entity/User.php`, `src/Service/Contacts/`,
  `src/Service/Credentials/`, `src/Controller/Admin/`,
  `src/Controller/Api/Hardware/`) : comptes, ESP32, serrures, contacts,
  credentials, permissions metier et administration technique.
- **Integration Numelib** (ce repertoire) : communication serveur-a-serveur avec
  le frontend Numelib, identifiants Teable `rec...`, controles des secrets,
  liaison du compte externe et representation JSON du snapshot.

Une installation Solaccess self-hosted **mono-administrateur** utilise `/admin`
et `/api/device/**` sans la moindre dependance au portail Numelib.

## Autorisation des utilisateurs du portail

L'association Numelib vers un compte Solaccess possede un unique etat
`enabled`. L'acces aux contacts, badges et codes du compte est autorise
**uniquement si** la liaison est active et que le compte Solaccess est actif.
Les droits de propriete sur chaque serrure, contact et credential restent
verifies par les services metier Symfony. Les ecritures transitant par le
Bridge necessitent en outre `PORTAL_BRIDGE_WRITE_SECRET`, distinct du secret
de lecture. Une liaison desactivee ne retire pas les badges deja programmes
dans les ESP32.

## Activation

Les routes de cette integration sont decouvertes via le `routing.controllers` de Symfony 7.4,
mais sont **non exploitables** sans configuration de secrets :

- `PORTAL_BRIDGE_SHARED_SECRET` : lecture utilisateur ;
- `PORTAL_BRIDGE_WRITE_SECRET` : ecriture utilisateur ;
- `PORTAL_BRIDGE_ADMIN_SECRET` et `PORTAL_BRIDGE_ADMIN_USER_IDS` : gestion
  administrative des liaisons, avec controle OTP et role admin sur le serveur
  Teable.

En l'absence de secrets, les verificateurs de la passerelle refusent l'acces.
Ne jamais communiquer ces secrets au navigateur, ni les confondre avec un
token d'API ESP32. Le serveur Teable reste responsable de verifier la session
OTP et le role Numelib avant d'emettre les headers `X-Numelib-*`.

## Compatibilite et stockage

Cette organisation ne change **aucune URL, aucun nom de route, aucune table SQL
ni aucun payload JSON**. L'entite Doctrine optionnelle
`Entity/SolaccessPortalAccountLink.php` est mappee a la table existante
`solaccess_portal_account_link` via `config/packages/doctrine.yaml`.

`Service/PortalAccountLinkManager.php` est utilise aussi par la commande CLI
`app:solaccess:portal-link`, de sorte que la logique de liaison ne soit pas
dupliquee. Les services metier Contacts/Credentials restent independants de
Numelib et reutilisables par d'autres interfaces a l'avenir.

Cette version **n'est pas** encore un bundle Composer installable/desinstallable.
Une installation autonome peut avoir la table de liaison inutilisee : le
deploiement est optionnel au niveau fonctionnel, pas au niveau du schéma.

## Lecture des journaux (portail utilisateur)

`GET /api/portal-bridge/solaccess/logs` expose **uniquement** les evenements
rattaches a une serrure dont l'ESP32 appartient au `User` associe a Numelib.
Le resolver existant impose le secret de lecture, la liaison active et le
compte actif. Parametres facultatifs : `deviceId`, `limit` (1 a 100, 50 par
defaut) et `beforeId` (curseur exclusif). Pagination par ID de reception
decroissant, sans compteur global ni acces aux journaux sans serrure.

La projection n'inclut **jamais** `rawPayload`, identifiants NFC/PIN, jetons
ESP32, `credentialIdentifier` ou `AccessLog.label`. Les seuls motifs publics
sont les codes audites `PIN_OK` et `PIN_INVALID` ; les textes libres de l'ESP32
ne sont pas exposes. Un nom de contact n'est montre que si le contact appartient
encore au proprietaire de la serrure. Ce contrat est reserve a l'adaptateur
Numelib ; aucun changement du coeur open source n'est necessaire.

## Etat et commande de deverrouillage (portail utilisateur)

- `GET /api/portal-bridge/solaccess/devices/{deviceId}/status` : etat physique **le plus recemment recu** de l'ESP32. Le parametre facultatif `commandId` suit **une seule** commande du meme appareil (404 pour tout autre appareil/compte).
- `POST /api/portal-bridge/solaccess/devices/{deviceId}/unlock` avec `Content-Type: application/json` et exactement `{}` : demande de deverrouillage ; repond `202` avec l'identifiant de `Command`.

La passerelle impose la liaison active, le proprietaire de l'ESP32, et respectivement le secret de lecture ou d'ecriture. Le service generique `Service/Commands/DeviceUnlockManager` est partage avec `/admin` et ne depend d'aucune integration. Il bloque une commande concurrente et impose **30 secondes entre deux commandes** sur un meme ESP32, avec verrou transactionnel de la ligne appareil. Les appareils et serrures desactives ne peuvent pas etre commandes.

**Important :** `status=processed` signifie uniquement qu'un `POST /api/device/status` a ete recu par Symfony depuis l'emission de la commande. Ce protocole ne contient pas d'acquittement explicite par ID de commande : ne jamais presenter `processed` comme une preuve physique de deverrouillage. Les champs `lockState` et `lastStatusAt` representent le dernier etat **connu**, pas un flux direct depuis le relais. Une interface peut interroger `status?commandId=...` toutes les quelques secondes jusqu'a l'expiration (15 s) puis s'arreter. Aucun retry automatique de POST apres un timeout reseau : verifier l'etat et demander une nouvelle confirmation.
