# MediaWiki MCP PHP – Guida in italiano

Server [Model Context Protocol](https://modelcontextprotocol.io/) per **una installazione MediaWiki**, pubblica o privata. Permette agli assistenti AI compatibili con MCP di leggere, cercare, analizzare e, se lo autorizzi, modificare il wiki.

È scritto in PHP puro: si installa caricando una cartella su un hosting HTTPS e scrivendo un file di configurazione. Non servono Docker, Node.js, pacchetti Composer, database aggiuntivi o processi sempre attivi: funziona anche su hosting condivisi.

La documentazione completa (in inglese) è in [INSTALLATION.md](INSTALLATION.md), [CONFIGURATION.md](CONFIGURATION.md), [AUTHENTICATION.md](AUTHENTICATION.md), [TOOLS.md](TOOLS.md), [PROXY.md](PROXY.md), [TROUBLESHOOTING.md](TROUBLESHOOTING.md), [ARCHITECTURE.md](ARCHITECTURE.md) e [MIGRATION.md](MIGRATION.md).

## Caratteristiche principali

- **69 strumenti MCP** in nove categorie (pagine, ricerca avanzata, categorie, cronologia, file, manutenzione, template, operazioni multiple, amministrazione). I 22 strumenti della 1.0.0 mantengono nomi e parametri.
- **Sola lettura come impostazione predefinita.** Modifiche, caricamenti, ripristini e cancellazioni si attivano separatamente.
- **Più client con permessi diversi**: token Bearer con profili `read-only`, `editor`, `administrator` o personalizzati, modalità OAuth 2.1 opzionale, elenco di strumenti per singolo token. I permessi effettivi sono sempre l'intersezione tra profilo del client, interruttori del server e diritti dell'utente MediaWiki.
- **Modifiche sicure**: controllo del revision ID su ogni modifica, anteprime con diff, ticket di conferma temporanei e **monouso** per cancellazioni, ripristini e operazioni multiple. Nessuna cancellazione massiva.
- **Conformità MCP**: Streamable HTTP con risposte JSON, JSON-RPC 2.0, versioni 2025-03-26, 2025-06-18, 2025-11-25 (con `initialize`) e la revisione stateless 2026-07-28 (`server/discover`, header di instradamento). Schemi di input e output, annotazioni, Resources, Resource Templates e Prompts.
- **Sicurezza**: verifica TLS rigorosa, controllo di Host e Origin, supporto ai reverse proxy, rate limiting, limiti di dimensione, validazione rigorosa degli input, download protetti da SSRF, audit log opzionale con oscuramento dei dati sensibili.
- **Prestazioni**: cache opzionale su filesystem firmata e isolata per client, retry con backoff esponenziale solo per le letture, gestione di `maxlag`, timeout e versione HTTP configurabili.
- **Diagnostica opzionale** da riga di comando o via HTTP protetto.

## Requisiti

- PHP 8.1–8.5 con le estensioni `curl` e `json` (`openssl` per OAuth; `mbstring` consigliata).
- Hosting HTTPS che consenta connessioni in uscita verso `api.php` del wiki.
- MediaWiki: verificato con 1.39.17, 1.43.14 e 1.47.1 su tutti gli strumenti.
- Consigliata una cartella privata scrivibile da PHP per rate limiting, ticket monouso, cache e audit log.

## Installazione in 5 minuti

1. **Scarica** lo ZIP della release (o clona il repository). Carica il contenuto di `src/` (`mcp/` nello ZIP) in una cartella come `https://wiki.example.org/mcp/`. Carica `config/` un livello sopra, possibilmente fuori dalla web root.
2. **Crea una bot password** sul wiki da *Speciale:BotPasswords*: nome applicazione `MCP`, permesso *Diritti di base* (aggiungi i permessi di modifica solo se abiliterai le scritture). Annota il nome `Account@MCP` e la password generata.
3. **Genera un token** sul tuo computer; la prima riga va nel client MCP, la seconda nella configurazione:

   ```sh
   php -r '$t = bin2hex(random_bytes(32)); echo $t, PHP_EOL, hash("sha256", $t), PHP_EOL;'
   ```

   In PowerShell senza PHP:

   ```powershell
   python -c "import secrets,hashlib; t=secrets.token_hex(32); print(t); print(hashlib.sha256(t.encode()).hexdigest())"
   ```

4. **Configura**: copia `config/config.example.php` in `config/config.php` e imposta almeno:

   ```php
   'enabled' => true,
   'api' => 'https://wiki.example.org/w/api.php',
   'endpoint' => 'https://wiki.example.org/mcp/index.php',
   'bot_user' => 'Account@MCP',
   'bot_password' => 'password-generata',
   'token_sha256' => 'seconda riga del comando',
   'secret_key' => 'output di: php -r "echo bin2hex(random_bytes(32));"',
   'storage_path' => '/home/account/mcp-storage',
   ```

5. **Collega** un client MCP con trasporto Streamable HTTP all'indirizzo `https://wiki.example.org/mcp/index.php` e l'header `Authorization: Bearer <prima riga>`. Prova `check-permissions`, poi `search` o `fetch`. Una visita dal browser restituisce `405` e una POST senza token `401`: significa che l'endpoint funziona.

Facoltativo: esegui `php diagnostics.php` sul server per un controllo completo (non mostra mai password, token o chiavi).

## Ordine di ricerca della configurazione

1. il file indicato dalla variabile d'ambiente `MEDIAWIKI_MCP_CONFIG`;
2. `../config/config.php` rispetto alla cartella `mcp/` (consigliato);
3. `config.php` accanto a `index.php` (struttura della 1.0.0).

Le variabili d'ambiente `MEDIAWIKI_MCP_*` sovrascrivono i valori del file (elenco completo in [CONFIGURATION.md](CONFIGURATION.md)).

## Permessi e profili

| Permesso | Strumenti | Interruttore del server | Diritto MediaWiki verificato |
| --- | --- | --- | --- |
| `read` | tutti gli strumenti di lettura | sempre attivo | `read` |
| `edit` | creazione, modifica, sezioni, sostituzioni, categorie, operazioni multiple | `allow_write` | `edit` (+ `createpage` per creare) |
| `move` | `move-page` | `allow_write` | `move` |
| `upload` | `upload-file` | `allow_upload` | `upload` |
| `restore` | `restore-revision` | `allow_write` + `allow_restore` | `edit` |
| `delete` | `prepare-delete`, `delete-page` | `allow_delete` | `delete` |

Profili predefiniti: `read-only` (lettura), `editor` (lettura, modifica, spostamento, caricamento), `administrator` (tutto). Esempio con più token:

```php
'tokens' => [
    ['name' => 'assistente', 'sha256' => '…', 'profile' => 'read-only'],
    ['name' => 'redattore',  'sha256' => '…', 'profile' => 'editor'],
    ['name' => 'report',     'sha256' => '…', 'profile' => 'read-only', 'tools' => ['get-wiki-health']],
],
'allow_write' => true,
'namespaces' => ['read' => null, 'write' => [0]],
```

Il vecchio `token_sha256` continua a funzionare e corrisponde a un token `default` con profilo `administrator`, limitato dagli interruttori `allow_*` come nella 1.0.0.

## Conferme per le operazioni distruttive

| Operazione | Passo 1 (nessuna modifica) | Passo 2 (dopo l'approvazione esplicita dell'utente) |
| --- | --- | --- |
| Cancellare una pagina | `prepare-delete` → `ticket` | `delete-page` con titolo, revisione, motivo, `ticket` e `confirmed: true` |
| Ripristinare una revisione | `compare-revisions` → `restorePreview` | `restore-revision` con i campi di `restorePreview`, `reason` e `confirmed: true` |
| Modifiche multiple | `batch-preview` → diff + `ticket` | `batch-update` con gli stessi `edits`, `reason`, `ticket` e `confirmed: true` |
| Categorie su più pagine | `batch-add-category` / `batch-remove-category` senza ticket | stessa chiamata con `ticket` e `confirmed: true` |

I ticket scadono dopo 5 minuti, sono legati al client e alle modifiche esatte, e **si usano una sola volta**. Se una pagina cambia nel frattempo, il ticket viene rifiutato e non si scrive nulla. Le operazioni multiple riportano l'esito per ogni pagina e proseguono anche se una singola pagina fallisce.

Il server verifica il ticket e i parametri, ma non può sapere se un essere umano ha davvero approvato: la conferma resta una regola del client MCP.

## Strumenti disponibili

L'elenco completo con i parametri è in [TOOLS.md](TOOLS.md). ✱ = presente dalla 1.0.0.

| Categoria | Lettura | Scrittura (da abilitare) |
| --- | --- | --- |
| Pagine | `fetch`✱, `list-pages`✱, `get-backlinks`✱, `get-page-info`, `get-page-sections`, `get-page-section`, `preview-edit`, `get-random-page`, `get-related-pages`, `get-page-links`, `get-external-links`, `get-redirects`, `get-subpages` | `create-page`✱, `update-page`✱, `append-page`✱, `move-page`✱, `update-page-section`, `replace-text` |
| Ricerca | `search`✱, `advanced-search`, `search-by-namespace`, `search-by-category`, `search-by-author`, `search-by-date`, `search-in-content` | — |
| Categorie | `get-categories`✱, `list-categories`✱, `get-category-members`✱, `get-category-tree`, `get-empty-categories`, `get-uncategorized-pages` | `add-category`, `remove-category` |
| Cronologia | `get-page-history`✱, `get-recent-changes`✱, `compare-revisions`✱, `get-revision`, `get-user-contributions`, `get-page-contributors` | `restore-revision`✱ |
| File | `get-file`✱, `list-files`, `get-file-history`, `get-unused-files` | `upload-file`✱ |
| Manutenzione | `get-orphan-pages`✱, `get-broken-links`✱, `get-wiki-statistics`, `get-short-pages`, `get-long-pages`, `get-double-redirects`, `get-broken-redirects`, `get-dead-end-pages`, `get-unused-categories`, `get-wiki-health` | — |
| Template | `list-templates`, `get-template`, `get-page-templates`, `get-template-usage`, `expand-templates` | — |
| Operazioni multiple | `batch-fetch`, `batch-preview` | `batch-update`, `batch-add-category`, `batch-remove-category` |
| Amministrazione | `check-permissions`✱ | `prepare-delete`✱, `delete-page`✱ |

Alcune funzioni richieste sono coperte da strumenti esistenti per evitare duplicati: `get-parent-categories` → `get-categories`; `get-file-info`, `get-file-usage`, `download-file` → `get-file`; `get-wanted-pages` → `get-broken-links` senza titolo.

**Resources**: `mediawiki://site/info`, `mediawiki://site/statistics`, `mediawiki://site/recent-changes`, `mediawiki://server/tools` e i template `mediawiki://page/{title}`, `mediawiki://revision/{revision}`, `mediawiki://category/{category}`, `mediawiki://file/{filename}`.

**Prompts**: `analyze-wiki-structure` (struttura del wiki), `find-outdated-content` (contenuti obsoleti), `organize-categories` (organizzazione delle categorie), `find-duplicate-pages` (pagine duplicate), `improve-internal-links` (collegamenti interni), `prepare-new-page` (nuova pagina), `assess-documentation-quality` (qualità della documentazione).

## Wiki pubblici

Per un wiki pubblico puoi lasciare vuoti `bot_user` e `bot_password`: l'accesso al wiki è anonimo e sempre in sola lettura. Con `'mode' => 'none'` anche i client non devono autenticarsi; in questo caso tutti condividono lo stesso limite di richieste, quindi valuta un reverse proxy con limiti per IP.

## Reverse proxy

- `proxy.mode = managed_key`: un proxy che termina TLS si autentica con l'header `X-MCP-Proxy-Key` (come `trust_managed_proxy` nella 1.0.0). Il file `proxy-key.php` contiene l'hash SHA-256 della chiave.
- `proxy.mode = trusted_proxies`: le richieste che arrivano dagli indirizzi elencati possono usare `X-Forwarded-Proto` e `X-Forwarded-For`.
- Le richieste con header `Origin` sono rifiutate, salvo le origini elencate in `allowed_origins`.

Dettagli ed esempi in [PROXY.md](PROXY.md) e nella cartella [examples](../examples/).

## Sicurezza in breve

- Il contenuto del wiki va trattato come **dato non attendibile**: una pagina può contenere istruzioni malevole rivolte all'assistente.
- Usa un account dedicato con i diritti minimi, un token per client e il profilo più ristretto possibile.
- Sul server sono salvati solo gli hash dei token. Password, token e ticket non finiscono mai nei log o nei messaggi di errore. La password del bot deve essere leggibile da PHP: tieni `config.php` fuori dalla web root o protetto (è incluso un `.htaccess`).
- Abilita la cache solo con una `storage_path` privata, perché vi vengono salvate copie delle pagine.
- Attiva modifiche, ripristini e cancellazioni solo dopo aver verificato permessi e backup.

Maggiori dettagli in [SECURITY.md](../SECURITY.md).

## Aggiornamento dalla versione 1.0.0

La 1.5.0 è retrocompatibile e il vecchio `config.php` funziona senza modifiche.

1. Fai un backup della cartella `mcp/`, compresi `config.php`, `proxy-key.php` e `issuer.pem`.
2. Elimina i vecchi `index.php`, `operations.php`, `advanced.php`, `auth.php` e carica il nuovo contenuto di `src/`.
3. Lascia i file privati dove sono oppure spostali (consigliato) in una cartella `config/` sopra `mcp/`.
4. Aggiungi facoltativamente `storage_path` e `secret_key`.
5. Esegui `php diagnostics.php` e chiama `check-permissions`.

Differenze da conoscere: gli argomenti non validi producono un risultato con `isError: true` invece di un errore JSON-RPC; i ticket sono ora monouso e legati al client; il rate limiting è attivo per impostazione predefinita. Tutti i dettagli in [MIGRATION.md](MIGRATION.md).

## Risoluzione dei problemi

| Risposta | Causa probabile |
| --- | --- |
| 503 `Missing configuration` / `Check config.php` | Configurazione assente o non valida: controlla il log degli errori o `php diagnostics.php`. |
| 403 `HTTPS and configured host required` | PHP non vede HTTPS o l'host non corrisponde a `endpoint`; dietro un proxy configura `proxy.mode`. |
| 401 `Token required` | Token errato o header `Authorization` rimosso dall'hosting (il `.htaccess` incluso lo inoltra). |
| `Bot login rejected` | Credenziali della bot password errate o limitate per IP. |
| `Revision changed` | La pagina è stata modificata da altri: rileggila. |
| `TLS verification of the wiki failed` | Certificato scaduto o CA privata: usa `http.ca_file`. La verifica non può essere disattivata. |

Altri casi in [TROUBLESHOOTING.md](TROUBLESHOOTING.md).

## Contribuire

Segnalazioni e pull request sono benvenute. Esegui `composer install` e `vendor/bin/phpunit`: i test usano un wiki simulato con dati sintetici, e una suite opzionale verifica ogni strumento contro un MediaWiki usa e getta in Docker. Leggi [CONTRIBUTING.md](../CONTRIBUTING.md). Le vulnerabilità vanno segnalate in privato come indicato in [SECURITY.md](../SECURITY.md).
