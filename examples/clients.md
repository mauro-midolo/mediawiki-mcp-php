# Connecting MCP clients

> **Not verified by this project.** The server is tested against the MCP specification (protocol versions 2025-03-26, 2025-06-18, 2025-11-25 and 2026-07-28), not against specific client products. The snippets below follow each client's documented configuration format at the time of writing; check the client's current documentation. Reports of tested setups are welcome.

What every client needs:

- **Transport**: Streamable HTTP (sometimes called "HTTP" or "streamable-http"), URL `https://wiki.example.org/mcp/index.php`.
- **Authentication**: header `Authorization: Bearer <token>`, or OAuth with your own authorization server when `mode` is `oauth`.
- Keep the token in the client's secret storage or an environment variable, never in a shared file.

## Generic JSON configuration

Many clients use a structure similar to:

```json
{
  "mcpServers": {
    "wiki": {
      "type": "http",
      "url": "https://wiki.example.org/mcp/index.php",
      "headers": { "Authorization": "Bearer ${MCP_WIKI_TOKEN}" }
    }
  }
}
```

## Command-line clients

Clients that register remote servers from the command line usually accept a transport, a URL and a header, for example:

```sh
<client> mcp add --transport http wiki https://wiki.example.org/mcp/index.php \
  --header "Authorization: Bearer $MCP_WIKI_TOKEN"
```

## Editors (VS Code-style `mcp.json`)

```json
{
  "inputs": [
    { "id": "wiki-token", "type": "promptString", "description": "Wiki MCP token", "password": true }
  ],
  "servers": {
    "wiki": {
      "type": "http",
      "url": "https://wiki.example.org/mcp/index.php",
      "headers": { "Authorization": "Bearer ${input:wiki-token}" }
    }
  }
}
```

## Clients that only support OAuth

Some hosted assistants connect to remote MCP servers only through OAuth. Use `mode: oauth` with an authorization server that can issue RS256 JWT access tokens whose audience is your `endpoint` ([docs/AUTHENTICATION.md](../docs/AUTHENTICATION.md)). The server publishes the RFC 9728 metadata at `<endpoint>?metadata=1` and in its `WWW-Authenticate` header. Dynamic client registration is not provided by this server; it depends on your authorization server.

## Testing by hand

```sh
TOKEN=…; URL=https://wiki.example.org/mcp/index.php
curl -s $URL -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'
curl -s $URL -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H 'MCP-Protocol-Version: 2025-11-25' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
```

A protocol inspector that supports Streamable HTTP with custom headers is useful to browse tools, resources and prompts interactively.
