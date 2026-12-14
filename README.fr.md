# laravel-deja

L'idempotence pour Laravel. Une requête, un job en file ou un bloc de code qui porte la même clé ne s'exécute qu'une fois, et chaque répétition reçoit le premier résultat.

[Read in English](README.md)

```php
Route::post('/orders', StoreOrderController::class)
    ->middleware(Idempotent::using());
```

```http
POST /orders
Idempotency-Key: 7c1d3f5e-4b0a-4e8b-9a8e-3f0f2c7d9b11
```

La première requête s'exécute et sa réponse est stockée. Un nouvel essai avec la même clé et le même contenu reçoit la réponse stockée, marquée par `Idempotency-Replayed: true`, et le contrôleur ne s'exécute pas une seconde fois.

## Sommaire

* [Garanties](#garanties)
* [Installation](#installation)
* [Protéger des routes](#protéger-des-routes)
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
* [Sécurité](#sécurité)
* [Mise à jour](#mise-à-jour)
* [Remerciements](#remerciements)

## Garanties

* **Une seule exécution par clé.** La clé est réservée de façon atomique avant l'exécution du contrôleur : insertion unique en base, script Lua sur Redis, `add` atomique sur le cache. Deux requêtes concurrentes avec la même clé ne s'exécutent jamais toutes les deux. La suite de tests le vérifie avec de vrais processus en concurrence sur MySQL, PostgreSQL, SQLite, Redis et les stores de cache.
* **Une clé ne fuit jamais d'une route ou d'un client à l'autre.** La clé stockée est un SHA256 du scope, de la méthode HTTP, de l'hôte, du chemin et de la clé du client. `PATCH /orders/1` et `PATCH /orders/2` avec la même clé client sont deux clés différentes.
* **Un contenu modifié est refusé.** Chaque réservation enregistre une empreinte de la requête. La même clé avec un autre contenu répond `422`, jamais le rejeu d'une réponse sans rapport.
* **Une requête encore en cours répond `409`** avec un en-tête `Retry-After`, au lieu de s'exécuter deux fois.
* **Les échecs peuvent être retentés.** Les erreurs serveur, les exceptions et les réponses impossibles à stocker libèrent la clé : le client réessaie avec la même clé.
* **Une requête plantée ne bloque pas sa clé pour toujours.** Une réservation est un bail. Une fois expiré, une autre requête reprend la clé, et le premier propriétaire ne peut plus écrire son résultat.

Nécessite PHP 8.2 ou plus et Laravel 11, 12 ou 13.

## Installation

```bash
composer require vherbaut/laravel-deja
php artisan vendor:publish --tag=deja-config
php artisan vendor:publish --tag=deja-migrations
php artisan migrate
```

Le driver base de données est celui par défaut. Les migrations créent la table `deja_keys`. Les traductions se publient avec `--tag=deja-translations` (anglais et français inclus).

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
    dontStore: [404],      // statuts jamais stockés sur cette route
));
```

L'alias `deja` fonctionne aussi, sans options : `->middleware('deja')`.

Dans un contrôleur, utilisez `HasMiddleware` :

```php
public static function middleware(): array
{
    return [new Middleware(Idempotent::using(scope: 'tenant'), only: ['store'])];
}
```

Sous Laravel 13, l'attribut `Idempotent` accepte les mêmes options :

```php
use Vherbaut\Deja\Attributes\Idempotent;

#[Idempotent(ttl: 60, dontStore: [409])]
public function store(StoreOrderRequest $request): JsonResponse
```

Par défaut, seuls `POST`, `PUT`, `PATCH` et `DELETE` sont protégés (`methods` dans la config).

### Ce que reçoit le client

| Situation | Réponse |
| --- | --- |
| Première requête avec une clé | Exécutée, la réponse est stockée |
| Même clé, même contenu, terminée | La réponse stockée, avec `Idempotency-Replayed: true` |
| Même clé, encore en cours | `409` avec `Retry-After` |
| Même clé, autre contenu | `422` |
| Pas de clé sur une route qui l'exige | `400` |
| Clé trop longue, non imprimable, ou pas un UUID quand il est exigé | `400` |

Les erreurs sont des documents `application/problem+json` ([RFC 9457](https://www.rfc-editor.org/rfc/rfc9457)), traduits en anglais et en français.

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

## Formulaires et directive @deja

Les formulaires classiques reçoivent une nouvelle clé à chaque affichage :

```blade
<form method="POST" action="/orders">
    @csrf
    @deja
    ...
</form>
```

Un double clic ou une nouvelle soumission envoie la même clé : la commande n'est créée qu'une fois. Le jeton CSRF est exclu de l'empreinte, pour qu'une session renouvelée ne transforme pas une nouvelle soumission en `422`. Les données flashées en session, comme `redirect()->with('status', 'Enregistré')`, sont stockées puis flashées à nouveau au rejeu : le formulaire soumis une seconde fois affiche toujours son message (`replay_flash`).

## Scopes

Un scope sépare les clés entre clients : deux utilisateurs qui envoient la même clé ne partagent jamais une réponse.

| Scope | Les clés appartiennent à |
| --- | --- |
| `user` (défaut) | L'utilisateur authentifié. Les invités se rabattent sur `ip`, `global`, ou `401`. |
| `token` | Le jeton d'API (Sanctum `currentAccessToken()` ou Passport `token()`). Les requêtes sans jeton se rabattent sur `user`, `ip`, `global`, ou `401`. |
| `tenant` | Le tenant renvoyé par la classe `TenantResolver` configurée dans `deja.scopes.tenant`. |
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

L'empreinte couvre la méthode, l'hôte, le chemin, la query string, le type de média, le corps et les fichiers envoyés (hachés selon leur contenu). Les clés JSON sont triées : leur ordre ne compte jamais.

Choisissez les champs par route quand un client ajoute des valeurs changeantes :

```php
use Vherbaut\Deja\Fingerprinting\Except;
use Vherbaut\Deja\Fingerprinting\Only;

Idempotent::using(fingerprint: new Except(['client_timestamp', 'meta.trace_id']))
Idempotent::using(fingerprint: new Only(['amount', 'currency']))
Idempotent::using(withHeaders: ['X-Account'])
```

Les champs utilisent la notation pointée. `withHeaders` ajoute des en-têtes de la requête à l'empreinte.

## Ce qui est stocké

* Les réponses `2xx`, `3xx` et `4xx` sont stockées, sauf `408`, `409`, `422` et `429`. Les `1xx` et `5xx` ne le sont jamais. Changez les règles globalement dans `status`, ou par route avec `store` et `dontStore` (codes ou plages comme `'5xx'`).
* Une réponse non stockée libère la clé : le client peut réessayer avec.
* Les réponses streamées, les téléchargements de fichiers et les corps de plus de `max_body_bytes` (1 Mio) ne peuvent pas être rejoués. Ils libèrent la clé et déclenchent `NotStorable` ; passez `unstorable` à `reject` pour lever une exception pendant le développement.
* Les corps de plus de `compress_over_bytes` sont stockés en gzip quand l'extension zlib est chargée.
* Les en-têtes `Date` et `Set-Cookie` ne sont jamais rejoués. Les cookies posés sur la réponse peuvent l'être avec `replay_cookies` ; ils sont stockés en clair, laissez donc l'option désactivée quand ils portent des secrets.

## Stores

| Driver | À utiliser quand |
| --- | --- |
| `database` (défaut) | Vous voulez des clés qui survivent à `cache:clear`, qu'on peut lister et purger. Une `connection` dédiée garde les réservations hors de vos transactions. |
| `redis` | Vous voulez les réservations les plus rapides. Chaque transition est un script Lua atomique. Nécessite phpredis ou predis. |
| `cache` | Vous avez déjà un store de cache avec des verrous atomiques (redis, memcached, dynamodb, database). Il ne sait ni lister, ni filtrer, ni purger les clés. |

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
});
```

Le callback s'exécute une fois par clé ; les appels suivants renvoient sa valeur sans l'exécuter. Les valeurs sont stockées en JSON : renvoyez `null`, des scalaires ou des tableaux. Un modèle ou un autre objet lève `UnreplayableValue` : renvoyez plutôt son identifiant. Tant que la clé s'exécute ailleurs, `Deja::once()` lève `OnceInProgress`, qui porte `retryAfter`. Une exception libère la clé. `ttl` et `lease` sont des arguments nommés facultatifs.

### Jobs en file : IdempotentJob

```php
use Vherbaut\Deja\Jobs\Middleware\IdempotentJob;

public function middleware(): array
{
    return [new IdempotentJob("sync-order:{$this->order->id}")];
}
```

* Une clé déjà exécutée supprime le job sans l'exécuter.
* Une clé en cours sur un autre worker remet le job en file jusqu'à la fin de son bail.
* Un job qui lève une exception, échoue ou se relâche lui-même libère la clé : sa nouvelle tentative s'exécute.
* Le bail vaut le `timeout` du job plus 30 secondes, ou `lease` de la config. Passez `ttl` et `lease` pour les changer.

### Requêtes sortantes : Http::idempotent()

```php
$response = Http::idempotent()
    ->retry(3, 200)
    ->post('https://psp.example/charges', $payload);
```

Chaque requête en préparation reçoit un UUID v7 dans l'en-tête `Idempotency-Key` (ou l'en-tête configuré dans `deja.header`) et le garde entre les tentatives. Passez votre propre clé et votre propre en-tête avec `Http::idempotent($key, 'X-Request-Id')`. Ne réutilisez une requête en préparation que pour la même opération : elle garde sa clé.

### Webhooks

```php
Route::post('/webhooks/github', GitHubWebhookController::class)
    ->middleware([VerifyGitHubSignature::class, Idempotent::webhook(header: 'X-GitHub-Delivery')]);

Route::post('/webhooks/stripe', StripeWebhookController::class)
    ->middleware([VerifyStripeSignature::class, Idempotent::webhook(input: 'id', ttl: 3 * 86400)]);
```

La clé est l'identifiant d'événement du fournisseur, lu dans un en-tête ou un champ du corps. Elle est obligatoire et partagée par tous les expéditeurs (scope `global`). Un événement renvoyé reçoit la réponse stockée ; le même identifiant avec un autre corps répond `422`. Vérifiez la signature avant ce middleware, et réglez `ttl` pour couvrir la fenêtre de renvoi du fournisseur.

## Tests

```php
use Vherbaut\Deja\Facades\Deja;

Deja::fake();

$this->postJson('/orders', $payload, ['Idempotency-Key' => 'k1']);
$this->postJson('/orders', $payload, ['Idempotency-Key' => 'k1']);

Deja::assertStored('/orders');
Deja::assertReplayed('/orders', times: 1);
Deja::assertNotStored('/refunds');
Deja::assertConflict('/orders');   // un 409 ou un 422
```

`Deja::fake()` remplace le store par un store en mémoire et enregistre ce qui se passe ; tout le reste s'exécute réellement.

## Commandes

```bash
php artisan deja:list --scope=user --id=42 --state=completed --json
php artisan deja:forget --key=7c1d3f5e-4b0a-4e8b-9a8e-3f0f2c7d9b11
php artisan deja:forget --scope=user --id=42
php artisan deja:prune
```

`deja:list` affiche les clés vivantes. `deja:forget` libère des clés pour qu'elles puissent resservir ; elle demande confirmation sauf avec `--force`, et déclenche `KeysForgotten` pour votre journal d'audit. `deja:prune` supprime les clés expirées ; planifiez-la sur les drivers database et redis :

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
| `KeyReleased` | Une clé est libérée après une erreur ou un statut non stocké |
| `NotStorable` | Une réponse ne peut pas être stockée, avec la raison |
| `OwnershipLost` | Un bail a expiré et une autre requête a repris la clé |
| `KeysForgotten` | `deja:forget` a supprimé des clés |

Tous se trouvent dans `Vherbaut\Deja\Events`.

## Erreurs

Affichez les erreurs à votre façon :

```php
Deja::renderErrorsUsing(fn (Problem $problem, Request $request) => response()->json([
    'error' => $problem->type->value,
], $problem->status, $problem->headers));
```

Ou liez votre propre `ProblemRenderer` dans `problem_renderer`. Le résolveur de clé, le calcul d'empreinte et la politique de réponse se remplacent de la même façon dans la config.

## Sécurité

* **Les clés du scope `global` sont partagées par tout le monde.** Quiconque connaît une clé peut lire sa réponse stockée. N'utilisez `global` qu'avec des clés que personne ne peut deviner : des UUID aléatoires, ou les identifiants d'événement d'un webhook dont vous vérifiez d'abord la signature.
* **Les réponses sont stockées telles quelles.** Elles vivent en clair dans votre base ou votre Redis. Évitez l'idempotence sur les routes qui renvoient des secrets, ou gardez un `ttl` court.
* **Les clés sont hachées.** La table contient un SHA256 de la clé, plus la clé du client pour le listage et le support.
* **Les horloges comptent.** Les baux et l'expiration utilisent l'horloge de l'application. Gardez vos serveurs synchronisés.

Signalez les failles comme décrit dans [SECURITY.md](SECURITY.md).

## Mise à jour

Voir le [CHANGELOG.md](CHANGELOG.md) pour les changements de chaque version et les étapes de mise à jour depuis la 0.1.

## Remerciements

laravel-deja a été écrit de zéro. Merci à [Wendell Adriel](https://github.com/WendellAdriel) pour [laravel-idempotency](https://github.com/WendellAdriel/laravel-idempotency), qui a montré combien Laravel avait besoin d'un package pour cela.

Publié sous [licence MIT](LICENSE).
