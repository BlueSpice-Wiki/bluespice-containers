# BlueSpice Galaxy "Deploy"
<img style="display:block;margin:auto" src="https://bluespice.com/wp-content/uploads/2026/09/BlueSpice-Galaxy_Logo_Textmarke.svg" alt="BlueSpice MediaWiki logo" width="188" />
Toolkit for containerized deployment of BlueSpice Galaxy Wiki.

## Deployment
Please follow the [installation guide](https://en.wiki5.bluespice.com/wiki/Setup:Installation_Guide/Docker) in the BlueSpice Helpdesk 📚. For questions and support, please use the contact [form 🌐](https://bluespice.com/contact/) or visit the [community forums 💡](https://community.bluespice.com/).

Copy `.env.sample` to `.env`, adjust it and run `./bluespice-deploy up -d`. The stack supports fresh installations only.

## Editions
Set `EDITION` in `.env`. Each edition has its own wiki image, the service images are the same.

| Service                        | `glacier` | `sky` | `sapphire` |
|--------------------------------|:---------:|:-----:|:----------:|
| Wiki, search, database, cache, PDF, diagram, wire | ✅ | ✅ | ✅ |
| Shared job queue (Redis/Valkey) | –        | ✅    | ✅         |
| Metadata store (NeoWiki)       | –         | ✅    | ✅         |
| CollabPads                     | ✅        | ✅    | ✅         |
| MCP server (WikiMCPTools, `<wiki>/_mcp/`) | ✅ | ✅ | ✅         |
| Antivirus (`ANTIVIRUS`)        | optional  | optional | optional |
| Let's Encrypt (`LETSENCRYPT`)  | optional  | optional | optional |
| Frontend cache (`FRONTENDCACHE`) | optional | optional | optional |
| Chat (`CHAT`)                  | –         | optional | optional |
| AI (`AI`, requires `CHAT`)     | –         | optional | optional |

Chat and AI require external services (e.g. an LLM provider) and are therefore opt-in.

## Images
By default, the images of the released versions are used:

| Edition          | Wiki image                                                        | Service images                                      |
|------------------|-------------------------------------------------------------------|-----------------------------------------------------|
| `glacier`        | `bluespice/galaxy-wiki` (Docker Hub)                              | `bluespice/galaxy-<service>` (Docker Hub)           |
| `sky`, `sapphire`| `docker.bluespice.com/bluespice-galaxy/<edition>/galaxy-wiki`     | `docker.bluespice.com/bluespice-galaxy/galaxy-<service>` |

`docker.bluespice.com` requires a login. `bluespice-deploy` asks for it, if required.

To load all images of all editions from a registry with the layout `<registry>/<edition>/galaxy-wiki` and
`<registry>/galaxy-<service>`, set `BLUESPICE_REGISTRY`:

| System                       | Setting                                                                   |
|------------------------------|---------------------------------------------------------------------------|
| Local/shared DEV and QA      | `BLUESPICE_REGISTRY=docker.bluespice.com/bluespice-galaxy-daily-builds`, `VERSION=1.0.x` |
| Production (hosted)          | `BLUESPICE_REGISTRY=docker.bluespice.com/bluespice-galaxy`, e.g. `VERSION=1.0.0` |

## Configuration
| Variable Name                | Default Value  | Description                                          | Optional |
|------------------------------|----------------|------------------------------------------------------|----------|
| `EDITION`                    | none           | `glacier`, `sky` or `sapphire`                       | No       |
| `VERSION`                    | none           | Tag of all images, e.g. `1.0.0`                      | No       |
| `DATADIR`                    | none           | Path to persistent volumes                           | No       |
| `BLUESPICE_REGISTRY`         | edition-specific | registry of all images, see [Images](#images)      | Yes      |
| `BLUESPICE_SERVICE_REPOSITORY`| edition-specific | pull the service images from an alternative repository | Yes |
| `BLUESPICE_WIKI_IMAGE`       | edition-specific | use an alternative image for the wiki-containers   | Yes      |
| `COMPOSE_PROJECT_NAME`       | `bluespice`    | use an alternate-docker-compose-name                 | Yes      |
| `ANTIVIRUS`                  | `false`        | enables ClamAV antivirus service                     | Yes      |
| `LETSENCRYPT`                | `false`        | enables LetsEcrpyt cert renew                        | Yes      |
| `FRONTENDCACHE`              | `false`        | enables the Varnish frontend cache for ResourceLoader and static files. When switching it off again, remove the container: `docker rm -f bluespice-frontendcache` | No |
| `FRONTENDCACHE_IMAGE`        | `bluespice/frontendcache:latest` | image of the frontend cache | No |
| `ADMIN_MAIL`                 | none           | contact e-mail for LetsEncrypt certificates          | No, if `LETSENCRYPT` is `true` |
| `TZ`                         | `UTC`          | Timezone for BlueSpice and container system time     | Yes      |
| `RESTART_POLICY`             | `unless-stopped` | restart policy of the long-running services        | Yes      |
| `RUN_BACKUP`                 | `false`        | enables the backup container (`backup` service)      | Yes      |
| `BACKUPDIR`                  | `${DATADIR}/backup` | path to the backups on the host                 | Yes      |
| `CHAT`                       | `false`        | enables [Chat service connection](https://en.wiki.bluespice.com/wiki/Manual:Extension/ChatBot), not available in `glacier` | Yes      |
| `AI`                         | `false`        | enables [AI service connection](https://en.wiki.bluespice.com/wiki/Manual:AI_integrations_-_Overview), requires `CHAT`, not available in `glacier` | Yes      |
| `CHATBOT_OAUTH_CLIENT_ID`    | none           | client ID of the OAuth consumer the chatbot uses to act on behalf of users, see [Chatbot OAuth consumer](#chatbot-oauth-consumer) | Yes |
| `CHATBOT_OAUTH_CLIENT_SECRET`| none           | client secret of the OAuth consumer of the chatbot, see [Chatbot OAuth consumer](#chatbot-oauth-consumer) | Yes |
| `PARALLEL_RUNJOBS_SERVICE_LOGLEVEL` | `error` (`WIKI_LOG_LEVEL` of the image) | log level of the job runner in `wiki-task` (`debug`, `info`, `notice`, `warn`, `error`) | Yes |

For more variables to set in `.env`, please also check [documentation](https://github.com/hallowelt/docker-bluespice-wiki/blob/main/README.md) of the image behind the wiki-containers.

## MCP server
The MCP server (`<wiki>/_mcp/`) has no access to the wiki on its own. The tools run on behalf of the users, with
their permissions, using OAuth2. The MCP server has no OAuth2 client of its own and needs no configuration in
`.env`. Instead, each MCP client (e.g. Claude Desktop) is registered on the wiki as an OAuth2 consumer. After the
installation, an administrator:

1. Proposes the consumer at `Special:OAuthConsumerRegistration/propose/oauth2` on the wiki (on the main wiki in a
   farm). The account needs a valid email address.
   - OAuth "callback" URL: the one of the MCP client, e.g. `http://localhost:3334/oauth/callback` for `mcp-remote`
   - "This consumer is for use only by …" (owner-only): not checked
   - Client is confidential: checked
   - Allowed OAuth2 grant types: "Authorization code" and "Refresh token"
   - Applicable grants: "Basic rights", "Edit existing pages", "Create, edit, and move pages" and
     "Delete pages, revisions, and log entries"
2. Approves the consumer at `Special:OAuthManageConsumers/proposed`.
3. Hands the client key and the client secret (shown only once) over to the users, who configure them in their
   MCP client.

## Chatbot OAuth consumer
With `AI` enabled, the chatbot calls the MCP server on behalf of the users. It needs an OAuth consumer on the
wiki with the callback URL `<WIKI_PROTOCOL>://<WIKI_HOST><WIKI_BASE_PATH>_chat/oauth/callback`. After the
installation, create it with the maintenance script `extensions/WikiMCPTools/maintenance/createChatbotOAuthConsumer.php`
(run in `wiki-task`), which prints the client ID and the client secret.
Set them in `.env` and recreate the AI service:
```
CHATBOT_OAUTH_CLIENT_ID=<client ID>
CHATBOT_OAUTH_CLIENT_SECRET=<client secret>
```
```
./bluespice-deploy up -d ai
```

If the environment variable `DEV_WIKI_DEBUG` is set, one can set the `debug-entrypoint` GPC (=`$_REQUEST`) to a value matching the `MW_ENTRY_POINT` constant in context of the application to enable full debug log to `stdout` for any call to the specified entry point.

## Upgrade notes

### CollabPads stores its sessions in the wiki database
CollabPads no longer uses MongoDB: the `collabpads-database` service is removed, and the sessions are stored in
the wiki database (tables `<DB_PREFIX>collabpadsbackend_*`, created when the backend starts). A session holds the
unsaved edits of a page, so open sessions must be dumped **before** the update, while MongoDB is still running.
Plan a short maintenance window: collaborative editing is unavailable from step 1 to step 3.

The container names below use the default `COMPOSE_PROJECT_NAME` `bluespice`.

1. Before the update, stop the CollabPads backend and dump the sessions:
   ```
   ./bluespice-deploy stop collabpads
   docker exec bluespice-collabpads-database mongoexport --quiet --db collabpads --collection sessions > collabpads-sessions.ndjson
   ```
2. Update the stack as usual (new version of this repository and new `VERSION`), and remove the old MongoDB
   container:
   ```
   ./bluespice-deploy up -d --remove-orphans
   ```
3. Right after the update, check the dump (writes nothing), then import it:
   ```
   docker exec -i bluespice-collabpads php maintenance/importFromMongo.php --dry-run < collabpads-sessions.ndjson
   docker exec -i bluespice-collabpads php maintenance/importFromMongo.php < collabpads-sessions.ndjson
   ```
   Each session is reported with its status. A page that already has a new session (because a user opened it
   before the import) is skipped. If a session failed, keep the dump and the old data directory.
4. When the sessions are back, delete the dump (it contains unsaved page content) and the old MongoDB data
   directory `${DATADIR}/database-collabpads`.
