# laravel-deja

> **[Read in English](README.md)**

[![Latest Version on Packagist](https://img.shields.io/packagist/v/vherbaut/laravel-deja.svg?style=flat-square)](https://packagist.org/packages/vherbaut/laravel-deja)
[![Tests](https://img.shields.io/github/actions/workflow/status/vherbaut/laravel-deja/tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/vherbaut/laravel-deja/actions/workflows/tests.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/vherbaut/laravel-deja.svg?style=flat-square)](https://packagist.org/packages/vherbaut/laravel-deja)
[![License](https://img.shields.io/packagist/l/vherbaut/laravel-deja.svg?style=flat-square)](LICENSE)

L'idempotence pour Laravel. Une requête, un job en file ou un bloc de code qui porte la même clé ne s'exécute qu'une fois, et chaque répétition reçoit le premier résultat.

```php
Route::post('/payments', StorePaymentController::class)
    ->middleware(Idempotent::using());
```

## Sommaire

* [Pourquoi l'idempotence](#pourquoi-lidempotence)
* [Ce qu'apporte laravel-deja](#ce-quapporte-laravel-deja)
* [Installation](#installation)
* [Cas d'usage](#cas-dusage)
* [Fonctionnement](#fonctionnement)
* [Protéger des routes](#protéger-des-routes)
* [L'attribut #[Idempotent]](#lattribut-idempotent)
* [Formulaires et directive @deja](#formulaires-et-directive-deja)
* [Scopes](#scopes)
* [Empreintes](#empreintes)
* [Ce qui est stocké](#ce-qui-est-stocké)
* [Stores](#stores)
* [Au-delà du HTTP](#au-delà-du-http)
* [Tests](#tests)
* [Commandes](#commandes)
* [Événements](#événements)
* [Erreurs](#erreurs)
* [Types d'erreur](#types-derreur)
* [Extension](#extension)
* [Référence de configuration](#référence-de-configuration)
* [Sécurité](#sécurité)
* [Mise à jour](#mise-à-jour)
* [Licence](#licence)

## Pourquoi l'idempotence

Le réseau lâche au mauvais moment. Une application mobile envoie « payer 50 EUR », la connexion coupe avant l'arrivée de la réponse, et l'application ne peut pas savoir si le paiement est passé. Réessayer risque de débiter le client deux fois. Ne pas réessayer risque de perdre la commande.

La même question revient partout :

* un utilisateur double-clique sur « Commander » ;
* un load balancer ou un proxy relance une requête trop lente à répondre ;
* Stripe, GitHub ou Shopify renvoient le même webhook parce que votre serveur a répondu en retard ;
* une file livre deux fois le même job, car les files promettent « au moins une fois », jamais « exactement une fois » ;
* votre propre code appelle un prestataire de paiement avec `retry(3)`, et le premier essai a expiré alors que le débit était fait.

L'idempotence rend la nouvelle tentative sans danger. Le client envoie une clé unique avec l'opération, en général dans un en-tête `Idempotency-Key`, et le serveur garantit qu'une clé produit un seul effet. Une répétition reçoit la première réponse au lieu de relancer l'opération. Stripe, Adyen et le brouillon IETF `Idempotency-Key` fonctionnent tous ainsi.

## Ce qu'apporte laravel-deja

laravel-deja tient cette promesse pour toute une application Laravel, avec un seul noyau partagé par les routes, les formulaires, les jobs, les webhooks, les appels sortants et le code ordinaire.

* **Une seule exécution par clé, même en concurrence.** La clé est réservée de façon atomique avant le début du travail : insertion unique en base, script Lua sur Redis, `add` atomique sur le cache. Deux requêtes concurrentes avec la même clé ne s'exécutent jamais toutes les deux. La suite de tests le vérifie avec de vrais processus en concurrence sur MySQL, PostgreSQL, SQLite, Redis et les stores de cache.
* **Une clé ne fuit jamais d'une route ou d'un client à l'autre.** La clé stockée est un SHA256 du scope, de la méthode HTTP, de l'hôte, du chemin réel et de la clé du client. `PATCH /orders/1` et `PATCH /orders/2` avec la même clé client sont deux clés différentes.
* **Un contenu modifié est refusé.** Chaque réservation enregistre une empreinte de la requête. La même clé avec un autre contenu répond `422`, jamais le rejeu d'une réponse sans rapport.
* **Une requête encore en cours répond `409`** avec un en-tête `Retry-After`, au lieu de s'exécuter deux fois.
* **Les échecs peuvent être retentés.** Les erreurs serveur, les exceptions et les réponses impossibles à stocker libèrent la clé : le client réessaie avec la même clé. Une erreur de validation n'est pas stockée non plus, qu'il s'agisse d'une `422` pour un client d'API ou de la redirection d'un formulaire web : le client corrige son contenu et le renvoie avec la même clé.
* **Une requête plantée ne bloque pas sa clé pour toujours.** Une réservation est un bail. Une fois expiré, une autre requête reprend la clé, et le premier propriétaire ne peut plus écrire son résultat.
* **Des stores durables.** Les clés vivent par défaut dans une table dédiée : `cache:clear` n'efface jamais vos garanties. Des drivers Redis et cache existent, et vous pouvez ajouter le vôtre.
* **Pensé pour la production et les tests.** Des événements pour la supervision, les commandes `deja:list`, `deja:forget` et `deja:prune`, des erreurs `application/problem+json` en anglais et en français, et `Deja::fake()` avec ses assertions.

Nécessite PHP 8.2 ou plus et Laravel 11, 12 ou 13.

## Installation

```bash
composer require vherbaut/laravel-deja
php artisan vendor:publish --tag=deja-config
php artisan vendor:publish --tag=deja-migrations
php artisan migrate
```

Le driver base de données est celui par défaut. Les migrations créent la table `deja_keys`. Les traductions se publient avec `--tag=deja-translations`.

## Cas d'usage

### Une API de paiement appelée par une application mobile

L'application génère un UUID quand l'utilisateur touche « Payer » et l'envoie à chaque tentative de ce paiement.

```php
Route::post('/api/payments', StorePaymentController::class)
    ->middleware(['auth:sanctum', Idempotent::using(scope: 'token', format: 'uuid', ttl: 86400)]);
```

Ce qui se passe :

1. La première requête débite la carte et répond `201`. La réponse est stockée pour une journée.
2. La connexion a coupé, l'application réessaie avec la même clé. Elle reçoit le `201` stocké avec `Idempotency-Replayed: true`. La carte n'est débitée qu'une fois.
3. Si la nouvelle tentative arrive pendant que la première débite encore, elle reçoit `409` avec un en-tête `Retry-After`, et l'application patiente avant de réessayer.
4. Si un bug de l'application réutilise la clé pour un autre montant, la requête reçoit `422` au lieu du reçu de quelqu'un d'autre.

Le scope `token` sépare les clés de deux jetons d'API : deux appareils d'un même utilisateur ne partagent jamais leurs réponses. Il lit le jeton par le guard qui a authentifié la requête : gardez `auth:sanctum` (ou `auth:api` pour Passport) sur la route, ou réglez `scopes.token.guard`.

### Un formulaire de commande soumis deux fois

```blade
<form method="POST" action="{{ route('checkout.store') }}">
    @csrf
    @deja
    <button>Commander</button>
</form>
```

```php
Route::post('/checkout', [CheckoutController::class, 'store'])
    ->name('checkout.store')
    ->middleware(Idempotent::using());

public function store(CheckoutRequest $request): RedirectResponse
{
    $order = $this->orders->place($request->user(), $request->validated());

    return to_route('orders.show', $order)->with('status', 'Commande enregistrée');
}
```

`@deja` place une nouvelle clé dans un champ caché à chaque affichage du formulaire. Un double clic envoie deux fois la même clé, et la commande n'est passée qu'une fois. Une seconde soumission qui arrive après la fin de la première reçoit la même redirection, avec le message « Commande enregistrée » flashé à nouveau. Si elle arrive pendant que la première s'exécute encore, elle reçoit tout de suite la page d'erreur `409`, sauf si `browser_wait` est réglé : le navigateur attend alors la première et reçoit la même redirection.

### Des webhooks livrés plusieurs fois

```php
Route::post('/webhooks/stripe', StripeWebhookController::class)
    ->middleware([VerifyStripeSignature::class, Idempotent::webhook(input: 'id', ttl: 3 * 86400)]);

Route::post('/webhooks/github', GitHubWebhookController::class)
    ->middleware([VerifyGitHubSignature::class, Idempotent::webhook(header: 'X-GitHub-Delivery')]);
```

Les fournisseurs réessaient pendant des jours quand votre serveur est lent. L'identifiant d'événement devient la clé : `charge.succeeded` n'est traité qu'une fois, même si Stripe l'envoie trois fois.

### Un job en file qui ne doit pas s'exécuter deux fois

```php
final class SendInvoice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public Order $order) {}

    public function middleware(): array
    {
        return [new IdempotentJob("send-invoice:{$this->order->id}")];
    }

    public function handle(Mailer $mailer): void
    {
        $mailer->to($this->order->customer)->send(new InvoiceMail($this->order));
    }
}
```

Le worker a envoyé le mail, puis il a été tué avant que la file n'acquitte le job : la file le livre à nouveau. Ou bien un listener a dispatché le job deux fois. Dans les deux cas, la seconde exécution trouve une clé terminée et le job est supprimé sans envoyer de second mail. Si le serveur de mail échoue, le job lève une exception, la clé est libérée et la nouvelle tentative de la file envoie le mail.

### Appeler un prestataire de paiement avec des nouvelles tentatives

```php
$charge = Http::idempotent()
    ->retry(3, 500)
    ->post('https://psp.example/charges', ['amount' => 5000, 'currency' => 'EUR']);
```

Le premier essai a expiré, mais le prestataire avait déjà effectué le débit. La nouvelle tentative porte la même clé : le prestataire renvoie le débit existant au lieu de débiter à nouveau.

### Un effet de bord dans du code ordinaire

```php
public function handle(UserVerified $event): void
{
    $bonusId = Deja::once("welcome-bonus:{$event->user->id}", fn () => $this->wallet->credit($event->user, 10)->id);
}
```

Les listeners, les observers et les commandes peuvent s'exécuter deux fois. Le bonus n'est crédité qu'une fois, et chaque appel suivant renvoie le même identifiant.

### Une API multi-tenant

```php
Deja::scope('tenant', fn (Request $request) => $request->route('tenant'));

Route::middleware(Idempotent::using(scope: 'tenant'))->group(function () {
    Route::post('/{tenant}/invoices', StoreInvoiceController::class);
});
```

Deux tenants qui utilisent la même clé ne voient jamais les réponses l'un de l'autre.

## Fonctionnement

```
                claim()                        complete()
   absente ─────────────────▶ processing ──────────────────▶ completed
     ▲                          │  bail + empreinte             résultat stocké
     │       release()          │                                    │
     └──────────────────────────┘                                    │
     ▲  exception, statut non stocké, bail expiré                    │
     └───────────────────────────────────────────────────────────────┘
                          ttl écoulé ou deja:forget
```

1. La clé est calculée à partir du scope, de la méthode, de l'hôte, du chemin et de la clé du client, puis réservée en une seule opération atomique qui renvoie aussi l'état courant.
2. Si la clé est libre, la requête la détient pendant le bail et s'exécute. L'empreinte est enregistrée immédiatement : une requête différente qui arrive entre temps reçoit déjà `422`.
3. À la fin de la requête, la politique de réponse décide : stocker la réponse (`completed`) ou libérer la clé (absente).
4. Une clé en `processing` répond `409`. Une clé en `completed` rejoue la réponse stockée, ou répond `422` quand l'empreinte diffère.

## Protéger des routes

`Idempotent::using()` renvoie une chaîne de middleware : ses options survivent à `php artisan route:cache`. Chaque option est facultative et reprend sinon la valeur de `config/deja.php`.

```php
use Vherbaut\Deja\Http\Middleware\Idempotent;

Route::post('/payments', StorePaymentController::class)->middleware(Idempotent::using(
    required: true,        // répondre 400 quand la clé manque
    ttl: 3600,             // secondes pendant lesquelles une réponse est rejouée
    lease: 30,             // secondes pendant lesquelles une réservation est tenue
    scope: 'token',        // à qui appartiennent les clés, voir Scopes
    format: 'uuid',        // "any" ou "uuid"
    store: [409],          // statuts stockés sur cette route en plus des défauts
    dontStore: [404],      // statuts jamais stockés sur cette route
));
```

Les autres options sont `fingerprint` et `withHeaders` (voir [Empreintes](#empreintes)), `keyHeader` et `keyInput` (voir plus bas), et `keyResolver`, `fingerprinter` et `responsePolicy` (voir [Extension](#extension)).

L'alias `deja` fonctionne aussi, sans options : `->middleware('deja')`. Sous Laravel 11 et 12, les contrôleurs utilisent `HasMiddleware` :

```php
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

final class OrderController implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware(Idempotent::using(scope: 'tenant'), only: ['store', 'update'])];
    }
}
```

Par défaut, seuls `POST`, `PUT`, `PATCH` et `DELETE` sont protégés (`methods` dans la config). Les autres méthodes passent sans contrôle.

### Ce que reçoit le client

| Situation | Réponse |
| --- | --- |
| Première requête avec une clé | Exécutée, la réponse est stockée |
| Même clé, même contenu, terminée | La réponse stockée, avec `Idempotency-Replayed: true` |
| Même clé, encore en cours | `409` avec `Retry-After`, le temps restant du bail. Si `browser_wait` est réglé, un navigateur attend d'abord la première requête, puis reçoit sa réponse |
| Même clé, autre contenu | `422` |
| Pas de clé sur une route qui l'exige | `400` |
| Clé trop longue, non imprimable, ou pas un UUID quand il est exigé | `400` |

Une navigation de navigateur, c'est-à-dire une requête qui demande `text/html` sans attendre de JSON, comme l'envoi d'un formulaire, reçoit la page d'erreur de l'application, rendue comme un `abort(409)`. Laravel ne fournit aucune page pour `400`, `409` et `422` : sans la vôtre, le visiteur voit un simple « 409 Conflict » sans explication, même quand la première soumission a abouti. Ajoutez `resources/views/errors/409.blade.php` (et `400`, `422`, ou un seul `4xx.blade.php`), où `$exception->getMessage()` contient le détail traduit, par exemple « Une requête avec cette clé d'idempotence est encore en cours de traitement. » Les clients d'API et JavaScript reçoivent des documents `application/problem+json` ([RFC 9457](https://www.rfc-editor.org/rfc/rfc9457)) :

```json
{
    "type": "https://github.com/vherbaut/laravel-deja#key-in-progress",
    "title": "Requête en cours",
    "status": 409,
    "detail": "Une requête avec cette clé d'idempotence est encore en cours de traitement. Réessayez dans 30 secondes."
}
```

### Les options sont des valeurs simples

Les options de route doivent survivre à `route:cache` : elles ne contiennent jamais de closure. Un comportement personnalisé se désigne par un nom : un scope enregistré avec `Deja::scope()`, ou le nom de classe d'un `ScopeResolver`, `KeyResolver`, `Fingerprinter` ou `ResponsePolicy`.

```php
Idempotent::using(scope: TeamScope::class, responsePolicy: StrictPolicy::class)
```

### Lire la clé ailleurs

La clé est lue dans l'en-tête `Idempotency-Key`, puis dans le champ `_deja_key`. Une route peut nommer son propre en-tête ou son propre champ ; elle ne lit alors que ceux-là :

```php
Idempotent::using(keyHeader: 'X-Request-Id')
Idempotent::using(keyInput: 'meta.request_id')
```

## L'attribut #[Idempotent]

Sous Laravel 13, protégez un contrôleur avec l'attribut `Vherbaut\Deja\Attributes\Idempotent` plutôt qu'avec un middleware de route. Il accepte les options de `Idempotent::using()`, plus `only` et `except` pour choisir les actions d'un contrôleur.

Sur une action :

```php
use Vherbaut\Deja\Attributes\Idempotent;
use Vherbaut\Deja\Fingerprinting\Except;

final class PaymentController
{
    #[Idempotent(scope: 'token', ttl: 86400, fingerprint: new Except(['client_timestamp']))]
    public function store(StorePaymentRequest $request): JsonResponse
    {
        // ...
    }

    public function preview(PreviewPaymentRequest $request): JsonResponse
    {
        // non protégée
    }
}
```

Sur le contrôleur entier, toutes les actions sont protégées (les lectures comme `GET` passent toujours sans contrôle) :

```php
#[Idempotent(scope: 'tenant', except: ['preview'])]
final class RefundController
{
    public function store(StoreRefundRequest $request): JsonResponse { /* ... */ }

    public function update(UpdateRefundRequest $request, Refund $refund): JsonResponse { /* ... */ }
}
```

L'attribut hérite de la classe `Illuminate\Routing\Attributes\Controllers\Middleware` de Laravel : Laravel le lit nativement et `route:cache` continue de fonctionner. Cette classe n'existe que depuis Laravel 13 : sous Laravel 11 et 12, utilisez `Idempotent::using()` sur la route ou `HasMiddleware`, comme plus haut.

## Formulaires et directive @deja

`@deja` affiche un champ caché qui contient un nouvel UUID :

```blade
<form method="POST" action="/orders">
    @csrf
    @deja
    ...
</form>
```

Un double clic ou une nouvelle soumission envoie la même clé : la commande n'est créée qu'une fois.

* Le jeton CSRF est exclu de l'empreinte, pour qu'une session renouvelée ne transforme pas une nouvelle soumission en `422`.
* Les données flashées en session, comme `redirect()->with('status', 'Enregistré')`, sont stockées puis flashées à nouveau au rejeu : le formulaire soumis une seconde fois affiche toujours son message (`replay_flash`).
* Un échec de validation n'est pas stocké : la redirection de Laravel vers le formulaire libère la clé, et l'utilisateur corrige le formulaire puis le renvoie avec la même clé. Une redirection avec des erreurs que vous flashez vous-même, comme `back()->withErrors(...)`, est stockée comme toute autre réponse, car la route a peut-être déjà débité ou enregistré quelque chose ; ses erreurs sont flashées à nouveau au rejeu. Une `ValidationException` libère toujours la clé, même levée à la main : validez avant tout effet de bord.
* Une seconde soumission qui arrive pendant que la première s'exécute encore reçoit tout de suite la page d'erreur `409`, et le navigateur l'affiche alors que la commande est bien passée. Réglez `browser_wait` (2 secondes suffisent souvent) pour qu'elle attende la première et reçoive la même redirection. Chaque requête en attente occupe un processus PHP jusqu'à cette durée : gardez-la courte avec peu de processus, ou désactivez le bouton d'envoi après le premier clic.

## Scopes

Un scope sépare les clés entre clients : deux utilisateurs qui envoient la même clé ne partagent jamais une réponse.

| Scope | Les clés appartiennent à |
| --- | --- |
| `user` (défaut) | L'utilisateur authentifié. Les invités se rabattent sur `ip`, `global`, ou `401` (`scopes.user.guest_fallback`). |
| `token` | Le jeton d'API (Sanctum `currentAccessToken()` ou Passport `token()`), lu par le guard qui a authentifié la requête (`scopes.token.guard`). Gardez `auth:sanctum` ou `auth:api` sur la route : un jeton Bearer qui arrive sur un guard de session lève `InvalidConfiguration` au lieu de se rabattre. Les requêtes sans jeton se rabattent sur `user`, `ip`, `global`, ou `401` (`scopes.token.fallback`). |
| `tenant` | Le tenant renvoyé par la classe `TenantResolver` configurée dans `scopes.tenant`, ou par `Deja::scope('tenant', ...)`. |
| `ip` | L'adresse IP du client. |
| `global` | Tout le monde. À réserver aux clés que personne ne peut deviner, voir [Sécurité](#sécurité). |

Enregistrez vos propres scopes dans un service provider :

```php
use Vherbaut\Deja\Facades\Deja;

Deja::scope('team', fn (Request $request) => $request->user()->current_team_id);
Deja::scope('tenant', fn (Request $request) => $request->route('tenant'));
```

La closure renvoie une chaîne, un entier ou un `Scope`. Utilisez ensuite le nom sur une route : `Idempotent::using(scope: 'team')`. Une classe qui implémente `Vherbaut\Deja\Contracts\ScopeResolver` fonctionne aussi. Un nom inconnu lève une exception à la première requête, avec la liste des scopes enregistrés.

## Empreintes

L'empreinte couvre la méthode, l'hôte, le chemin, la query string, le type de média, le corps et les fichiers envoyés (leur champ, leur nom, leur type, leur taille et un hash de leur contenu). Les clés JSON sont triées : leur ordre ne compte jamais.

Choisissez les champs par route quand un client ajoute des valeurs changeantes, comme un horodatage ou un identifiant de trace :

```php
use Vherbaut\Deja\Fingerprinting\Except;
use Vherbaut\Deja\Fingerprinting\Only;

Idempotent::using(fingerprint: new Except(['client_timestamp', 'meta.trace_id']))
Idempotent::using(fingerprint: new Only(['amount', 'currency']))
Idempotent::using(withHeaders: ['X-Account'])
```

Les champs utilisent la notation pointée. `withHeaders` ajoute des en-têtes de la requête à l'empreinte. Les champs de premier niveau listés dans `fingerprint.except` (le jeton CSRF par défaut) sont exclus sur toutes les routes.

## Ce qui est stocké

* Les réponses `2xx`, `3xx` et `4xx` sont stockées, sauf `408`, `409`, `422` et `429`. Les `1xx` et `5xx` ne le sont jamais. Changez les règles globalement dans `status`, ou par route avec `store` et `dontStore` (codes ou plages comme `'5xx'`).
* Une réponse non stockée libère la clé : le client peut réessayer avec.
* Les réponses streamées, les téléchargements de fichiers et les corps de plus de `max_body_bytes` (1 Mio) ne peuvent pas être rejoués. Ils libèrent la clé et déclenchent `NotStorable` ; passez `unstorable` à `reject` pour lever une exception pendant le développement.
* Les corps de plus de `compress_over_bytes` sont stockés en gzip quand l'extension zlib est chargée.
* Les en-têtes `Date` et `Set-Cookie` ne sont jamais rejoués. Les cookies posés sur la réponse peuvent l'être avec `replay_cookies` ; ils sont stockés en clair, laissez donc l'option désactivée quand ils portent des secrets.

## Stores

| Driver | À utiliser quand |
| --- | --- |
| `database` (défaut) | Vous voulez des clés qui survivent à `cache:clear`, qu'on peut lister et purger. Une `connection` dédiée garde les réservations hors de vos transactions : une réservation faite sur elle survit au rollback d'une transaction de l'application. |
| `redis` | Vous voulez les réservations les plus rapides. Chaque transition est un script Lua atomique. Nécessite phpredis ou predis. |
| `cache` | Vous avez déjà un store de cache avec des verrous atomiques (redis, memcached, dynamodb, database). Nommez un store dédié dans `cache_store` : le store par défaut est vidé par `cache:clear`. Il ne sait ni lister, ni filtrer, ni purger les clés. |

Choisissez le driver avec `DEJA_STORE`. Tous les drivers lisent l'horloge de l'application : gardez vos serveurs synchronisés avec NTP.

### Votre propre driver

```php
Deja::extend('dynamo', fn (Application $app) => new DynamoStore($app->make(DynamoDbClient::class)));
```

Puis réglez `DEJA_STORE=dynamo`. Le driver implémente `Vherbaut\Deja\Contracts\IdempotencyStore`. Vérifiez qu'il respecte la machine à états commune à tous les drivers avec les tests de contrat publiés :

```php
use Vherbaut\Deja\Testing\IdempotencyStoreContract;

final class DynamoStoreTest extends TestCase
{
    use IdempotencyStoreContract;

    protected function makeStore(): IdempotencyStore
    {
        return new DynamoStore(...);
    }
}
```

## Au-delà du HTTP

### Exécuter du code une fois : Deja::once()

```php
$invoice = Deja::once("invoice:{$order->id}:send", function () use ($order) {
    $invoice = $this->billing->send($order);

    return ['number' => $invoice->number];
}, ttl: 86400);
```

* Le callback s'exécute une fois par clé ; les appels suivants renvoient sa valeur sans l'exécuter.
* Les valeurs sont stockées en JSON : renvoyez `null`, des scalaires ou des tableaux. Un modèle ou un autre objet lève `UnreplayableValue` : renvoyez plutôt son identifiant. Le callback s'est déjà exécuté quand l'exception est levée, et la clé reste utilisée jusqu'à son `ttl` : les appels suivants la relèvent sans exécuter le callback.
* Tant que la clé s'exécute ailleurs, `Deja::once()` lève `OnceInProgress`, qui porte `retryAfter`.
* Une exception libère la clé : l'appel suivant s'exécute à nouveau.

### Jobs en file : IdempotentJob

```php
use Vherbaut\Deja\Jobs\Middleware\IdempotentJob;

public function middleware(): array
{
    return [new IdempotentJob("sync-order:{$this->order->id}", ttl: 86400)];
}
```

* Une clé déjà exécutée supprime le job sans l'exécuter.
* Une clé en cours sur un autre worker remet le job en file jusqu'à la fin de son bail.
* Un job qui lève une exception, échoue ou se relâche lui-même libère la clé : sa nouvelle tentative s'exécute.
* Le bail vaut le `timeout` du job plus 30 secondes, ou `lease` de la config. Passez `lease` pour le changer.
* Le job doit utiliser le trait `InteractsWithQueue`, comme tous les jobs générés par Laravel.

### Requêtes sortantes : Http::idempotent()

```php
$response = Http::idempotent()
    ->retry(3, 200)
    ->post('https://psp.example/charges', $payload);
```

Chaque requête en préparation reçoit un UUID v7 dans l'en-tête `Idempotency-Key` (ou l'en-tête configuré dans `deja.header`) et le garde entre les tentatives. Passez votre propre clé et votre propre en-tête avec `Http::idempotent("charge:{$order->id}", 'X-Request-Id')`. Ne réutilisez une requête en préparation que pour la même opération : elle garde sa clé.

### Webhooks : Idempotent::webhook()

```php
Idempotent::webhook(header: 'X-GitHub-Delivery')
Idempotent::webhook(input: 'id', ttl: 3 * 86400)
```

La clé est l'identifiant d'événement du fournisseur, lu dans un en-tête ou dans un champ du corps en notation pointée. Elle est obligatoire et partagée par tous les expéditeurs (scope `global`). Un événement renvoyé reçoit la réponse stockée ; le même identifiant avec un autre corps répond `422`. Vérifiez la signature avant ce middleware, et réglez `ttl` pour couvrir la fenêtre de renvoi du fournisseur. `lease`, `store`, `dontStore` et `fingerprint` sont aussi acceptés.

## Tests

```php
use Vherbaut\Deja\Facades\Deja;

it('débite une seule fois quand l\'application réessaie', function () {
    Deja::fake();

    $this->postJson('/api/payments', $payload, ['Idempotency-Key' => 'k1'])->assertCreated();
    $this->postJson('/api/payments', $payload, ['Idempotency-Key' => 'k1'])->assertCreated();

    Deja::assertStored('/api/payments');
    Deja::assertReplayed('/api/payments', times: 1);
});
```

`Deja::fake()` remplace le store par un store en mémoire et enregistre ce qui se passe ; tout le reste s'exécute réellement. Les assertions sont `assertStored`, `assertReplayed`, `assertNotStored` et `assertConflict` (un `409` ou un `422`). Chacune prend le chemin et, sauf `assertNotStored`, un nombre de fois facultatif.

## Commandes

```bash
php artisan deja:list --scope=user --id=42 --state=completed --json
php artisan deja:forget --key=7c1d3f5e-4b0a-4e8b-9a8e-3f0f2c7d9b11
php artisan deja:forget --scope=user --id=42
php artisan deja:prune
```

* `deja:list` affiche les clés vivantes, filtrées par `--scope`, `--id`, `--key` et `--state`, en tableau ou en `--json`.
* `deja:forget` libère des clés pour qu'elles puissent resservir, par exemple après la correction d'un bug qui a stocké une mauvaise réponse. Elle accepte `--key`, `--scope` et `--id`, ou `--all`, demande confirmation sauf avec `--force`, et déclenche `KeysForgotten` pour votre journal d'audit.
* `deja:prune` supprime les clés expirées. Planifiez-la sur les drivers database et redis :

```php
Schedule::command('deja:prune')->hourly();
```

Le driver cache laisse les clés expirer d'elles-mêmes et ne sait pas les lister ni les oublier par filtre.

## Événements

| Événement | Déclenché quand |
| --- | --- |
| `KeyClaimed` | Une clé est réservée et le travail commence |
| `ResponseStored` | Un résultat est stocké |
| `ResponseReplayed` | Un résultat stocké est rejoué |
| `KeyInProgress` | Une clé est encore en cours (409) |
| `FingerprintMismatch` | Une clé revient avec un autre contenu (422) |
| `KeyReleased` | Une clé est libérée après une erreur, un échec de validation ou un statut non stocké, avec la raison |
| `NotStorable` | Une réponse ne peut pas être stockée, avec la raison |
| `OwnershipLost` | Un bail a expiré et une autre requête a repris la clé |
| `KeysForgotten` | `deja:forget` a supprimé des clés |

Tous se trouvent dans `Vherbaut\Deja\Events`. Écoutez `ResponseReplayed` et `FingerprintMismatch` pour mesurer la fréquence des nouvelles tentatives, et `OwnershipLost` pour repérer les requêtes plus lentes que leur bail.

## Erreurs

Affichez les erreurs à votre façon :

```php
Deja::renderErrorsUsing(fn (Problem $problem, Request $request) => response()->json([
    'error' => $problem->type->value,
], $problem->status, $problem->headers));
```

Ou liez votre propre `ProblemRenderer` dans `problem_renderer`. Le renderer par défaut confie les navigations de navigateur au gestionnaire d'exceptions de l'application : `resources/views/errors/{status}.blade.php` les met en forme. Les messages viennent des traductions `deja::errors` ; publiez-les avec `--tag=deja-translations` pour changer leur formulation ou ajouter une langue.

## Types d'erreur

Le `type` de chaque document d'erreur pointe vers l'une des sections de la [version anglaise](README.md#error-types).

* **`missing-key`** (`400`) : la route exige une clé et la requête n'en porte aucune, ni dans l'en-tête ni dans le champ (ou dans l'en-tête ou le champ nommé par la route). Envoyez une nouvelle clé, par exemple un UUID, avec chaque nouvelle opération.
* **`invalid-key`** (`400`) : la clé est vide, plus longue que `max_length`, contient autre chose que de l'ASCII imprimable, ou n'est pas un UUID sur une route qui l'exige.
* **`fingerprint-mismatch`** (`422`) : la clé a déjà servi pour une autre requête (autre contenu, chemin ou méthode). Une clé correspond à une opération ; envoyez une nouvelle clé pour une nouvelle opération. Les champs changeants peuvent être exclus de l'empreinte, voir [Empreintes](#empreintes).
* **`key-in-progress`** (`409`) : une requête avec cette clé est encore en cours. Attendez le nombre de secondes indiqué par `Retry-After`, puis réessayez avec la même clé pour obtenir son résultat.

## Extension

Chaque brique est un contrat de `Vherbaut\Deja\Contracts`, remplaçable globalement dans la config ou par route avec un nom de classe.

| Contrat | Décide | Clé de config | Option de route |
| --- | --- | --- | --- |
| `KeyResolver` | Où la clé est lue | `key_resolver` | `keyResolver` |
| `ScopeResolver` | À qui appartient la clé | `scope` | `scope` |
| `Fingerprinter` | Ce qui rend deux requêtes égales | `fingerprinter` | `fingerprinter` |
| `ResponsePolicy` | Quelles réponses sont stockées | `response_policy` | `responsePolicy` |
| `ProblemRenderer` | L'apparence des erreurs | `problem_renderer` | |
| `IdempotencyStore` | Où vivent les clés | `store` avec `Deja::extend()` | |
| `TenantResolver` | Le tenant du scope `tenant` | `scopes.tenant` | |

Par exemple, une politique qui stocke aussi les réponses `409` de vos propres conflits :

```php
final class StoreConflicts implements ResponsePolicy
{
    public function __construct(private DefaultResponsePolicy $default) {}

    public function shouldStore(Response $response, RouteOptions $options): bool
    {
        return $response->getStatusCode() === 409 || $this->default->shouldStore($response, $options);
    }
}

Route::post('/bookings', StoreBookingController::class)
    ->middleware(Idempotent::using(responsePolicy: StoreConflicts::class));
```

## Référence de configuration

| Clé | Défaut | Rôle |
| --- | --- | --- |
| `store` | `database` (`DEJA_STORE`) | `database`, `redis`, `cache` ou un driver ajouté avec `Deja::extend()` |
| `connection` | `null` (`DEJA_DB_CONNECTION`) | Connexion du driver base de données |
| `table` | `deja_keys` | Table du driver base de données |
| `redis_connection` | `default` (`DEJA_REDIS_CONNECTION`) | Connexion du driver redis |
| `cache_store` | `null` (`DEJA_CACHE_STORE`) | Store du driver cache ; null utilise le store par défaut, que `cache:clear` vide |
| `ttl` | `86400` | Secondes pendant lesquelles une réponse terminée est rejouée |
| `lease` | `60` | Secondes pendant lesquelles une réservation est tenue |
| `header` | `Idempotency-Key` | En-tête qui porte la clé |
| `input` | `_deja_key` | Champ qui porte la clé, rempli par `@deja` |
| `required` | `true` | Répondre `400` quand la clé manque |
| `max_length` | `255` | Longueur maximale d'une clé |
| `format` | `any` | `any` ou `uuid` |
| `methods` | `POST`, `PUT`, `PATCH`, `DELETE` | Méthodes protégées |
| `scope` | `user` | Scope par défaut |
| `scopes.user.guard` | `null` | Guard du scope `user` |
| `scopes.user.guest_fallback` | `ip` | `ip`, `global` ou `null` (401) pour les invités |
| `scopes.token.guard` | `null` | Guard du scope `token` |
| `scopes.token.fallback` | `user` | `user`, `ip`, `global` ou `null` (401) sans jeton |
| `scopes.tenant` | `null` | Classe `TenantResolver` du scope `tenant` |
| `fingerprint.except` | `['_token']` | Champs exclus de toutes les empreintes |
| `status.store` | `[]` | Statuts stockés en plus des défauts |
| `status.dont_store` | `[408, 409, 422, 429]` | Statuts jamais stockés |
| `unstorable` | `release` | `release` ou `reject` pour les réponses impossibles à stocker |
| `max_body_bytes` | `1048576` | Plus grand corps stocké, `null` sans limite |
| `compress_over_bytes` | `1024` | Compresser en gzip au-delà de cette taille, `null` jamais |
| `replay_cookies` | `false` | Rejouer les cookies posés sur la réponse |
| `replay_flash` | `true` | Rejouer les données flashées en session |
| `strip_headers` | `[]` | En-têtes jamais rejoués, en plus de `Date` et `Set-Cookie` |
| `replay_header` | `Idempotency-Replayed` | En-tête qui marque les réponses rejouées |
| `browser_wait` | `null` | Secondes pendant lesquelles un navigateur attend une clé en cours avant de recevoir `409` ; chaque requête en attente occupe un processus PHP. `null` n'attend jamais |
| `key_resolver`, `fingerprinter`, `response_policy`, `problem_renderer` | Classes fournies | Voir [Extension](#extension) |

## Sécurité

* **Les clés du scope `global` sont partagées par tout le monde.** Quiconque connaît une clé peut lire sa réponse stockée. N'utilisez `global` qu'avec des clés que personne ne peut deviner : des UUID aléatoires, ou les identifiants d'événement d'un webhook dont vous vérifiez d'abord la signature.
* **Les réponses sont stockées telles quelles.** Elles vivent en clair dans votre base ou votre Redis. Évitez l'idempotence sur les routes qui renvoient des secrets, ou gardez un `ttl` court.
* **Les clés sont hachées.** La table contient un SHA256 de la clé, plus la clé du client pour le listage et le support.
* **Les horloges comptent.** Les baux et l'expiration utilisent l'horloge de l'application. Gardez vos serveurs synchronisés.

Signalez les failles comme décrit dans [SECURITY.md](SECURITY.md).

## Mise à jour

Voir le [CHANGELOG.md](CHANGELOG.md) pour les changements de chaque version et les étapes de mise à jour depuis la 0.1, la 1.0 et la 1.1.

## Licence

Publié sous [licence MIT](LICENSE).
