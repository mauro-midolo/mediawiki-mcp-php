# Installazione in italiano

Usa un hosting HTTPS con PHP 8.1 o successivo, cURL e certificati CA aggiornati. Verifica che il server possa raggiungere api.php della wiki. Su hosting condivisi controlla le connessioni in uscita.

1. Crea un account dedicato e genera una password bot da Special:BotPasswords. Inizia con i diritti di base.
2. Carica solo il contenuto di src in una cartella come /mcp/. Proteggi i file privati come indicato in [SECURITY.md](../SECURITY.md).
3. Copia config.example.php in config.php. Inserisci gli URL HTTPS di api.php e dell’endpoint pubblico, il nome completo del bot e la password generata.
4. Genera un token sul tuo PC, ad esempio in PowerShell con Python.

```powershell
python -c "import secrets,hashlib; t=secrets.token_hex(32); print(t); print(hashlib.sha256(t.encode()).hexdigest())"
```

5. Conserva la prima riga nell’archivio sicuro del client. Copia la seconda in token_sha256. Se usi Nginx come reverse proxy segui [PROXY.md](PROXY.md) con una chiave diversa.
6. Imposta enabled a true. Collega un client MCP Streamable HTTP che supporti un Bearer Token statico e prova check-permissions, list-pages e fetch.
7. Abilita le operazioni di modifica solo dopo aver verificato permessi e backup. Chiedi al client di attendere sempre una conferma umana prima di cancellare o ripristinare. La conferma è una regola del client, il server controlla soltanto il ticket e i parametri.

Questa edizione è autonoma. Chi aggiorna una precedente installazione privata deve riportare le proprie impostazioni nel nuovo modello di configurazione. Il file di esempio non contiene credenziali.
