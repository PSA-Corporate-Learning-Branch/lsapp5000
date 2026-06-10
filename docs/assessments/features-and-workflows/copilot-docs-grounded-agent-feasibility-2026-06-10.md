# Copilot Docs-Grounded Agent Feasibility Assessment

Date: 2026-06-10

## Executive Summary

The original question: can LSApp put a button on a page that launches a Microsoft Copilot chat already grounded in the application's documentation, so it can answer questions about the app properly?

**Yes — this is a real, supported pattern**, with one important architectural caveat: the documentation gets attached to a **pre-built agent**, not injected into the chat at button-click time. There is no mechanism where a link dynamically feeds arbitrary content into a vanilla Copilot session. Instead:

1. An agent is created once (via M365 Copilot Agent Builder or Copilot Studio) with the docs registered as a knowledge source.
2. The LSApp button is simply a link to that agent (a shareable deep link that opens M365 Copilot chat with the agent selected), or an embed of it (Copilot Studio agents can be iframed into a web page).

The recommended path for LSApp:

1. Mirror the documentation (markdown in the GitHub docs repo, already synced into the documentation hub) into a SharePoint document library, **renaming `.md` → `.txt`** — raw markdown files are not supported as Copilot knowledge sources, but the same bytes with a `.txt` extension index fine.
2. Run the mirror as a scheduled task in the unified scheduler, uploading via Microsoft Graph with an Entra app registration scoped to one site (`Sites.Selected`).
3. Build an Agent Builder agent pointed at the library, share it org-wide, and link to it from LSApp.

The LSApp-side work is roughly a day (a `tools/` CLI script, a `scheduled_tasks` row, a settings tab for Graph credentials). The real bottlenecks are org-side: Entra app registration approval in the BC Gov tenant, whether agent creation is enabled/licensed for IDIR users, and SharePoint self-service site creation policy. None of these are verifiable from outside the tenant; each has a fast empirical check (documented below).

## How the Pattern Works

### Two routes to a grounded agent

- **Agent Builder** (the lightweight "create agent" flow inside M365 Copilot): create a declarative agent and add knowledge sources — SharePoint sites/folders/files, public website URLs, or Graph connectors. If the docs live in (or are mirrored to) SharePoint, the agent is pointed at that library and answers questions grounded in those docs.
- **Copilot Studio** (the heavier low-code product): same knowledge-source idea, plus genuine **MCP server support** — an agent can be given an MCP server URL via the onboarding wizard and pull live context from it. "The documentation, MCP'ed in" is literally possible here, if an MCP server were stood up in front of the docs. For an intranet PHP app this means exposing and operating an MCP endpoint plus getting the connector allowed by tenant admins — more elegant, more friction.

### The button

- Agents shared with the org (or specific users) get a **shareable link** that opens M365 Copilot chat with the agent already selected. That link is the button's `href`.
- Copilot Studio agents can additionally be **embedded** directly in a web page (iframe embed code), dropped onto a SharePoint page via the Copilot Studio web part, or published as a Teams app.

### Caveats

- **Permissions follow the user, not the agent.** A SharePoint-grounded agent only answers from docs the clicking user can already read. If the user lacks access to a knowledge source, it is silently excluded from responses.
- **Licensing is the fiddly part.** SharePoint/Graph grounding is treated as a premium capability — depending on configuration it requires the *user* to hold an M365 Copilot license, whereas Copilot Studio agents can run on org-level capacity/message packs instead. Confirm before promising anyone a button.
- **Tenant gating.** Whether Agent Builder, Copilot Studio, and MCP connectors are enabled on the BC Gov tenant is an OCIO/tenant-admin decision (agent creation and MCP connectors can both be admin-gated via Power Platform policies). Fast check: sign into `m365.cloud.microsoft/chat` with an IDIR account and see if "Create agent" appears; same for `copilotstudio.microsoft.com`. The "Copilot for Government" caveats found online concern US GCC clouds and do not apply to BC.

## Mirroring the Docs into SharePoint

### The markdown gotcha

Raw `.md` files **do not work** as Copilot knowledge. Markdown files in a SharePoint library are not retrievable or citable as a knowledge source — a known limitation still open as of May 2026. Supported formats: docx, pptx, pdf, txt, csv.

The blocker is purely the file-extension allowlist, not the content — markdown *is* plain text. So the fix, cheapest first:

- **Rename `.md` → `.txt`.** The markdown syntax rides along as plain text, which the model reads fine — arguably better, since `##` heading markers carry document structure. Zero dependencies. **This is the recommended starting point.**
- **Convert with pandoc to PDF or DOCX** — only worth it for citation click-through cosmetics: when Copilot cites a source, a `.txt` opens as raw markdown in the browser (functional but homely), while PDF/DOCX renders like a document. Retrieval quality is not the issue.
- Either way, **append a one-line footer during the mirror** (`Source: <documentation hub URL>`) so anyone clicking through a citation has a link to the canonical page where the markdown renders properly. With that footer, the `.txt` route's only downside is neutralized, and "conversion" is literally `copy docs/**/*.md → library/**/*.txt` plus one appended line. Pandoc can be swapped in later without changing anything else.

It is also worth rewriting relative links to absolute documentation-hub URLs during the copy, since inter-doc links are dead in the mirrored copies.

### Sync job design

Fits the existing LSApp stack directly:

- **Source**: the docs repo is already pulled for the documentation hub (`includes/documentation_service.php`, `githubDownloadRepoZip()` in `includes/github_client.php`). The new scheduled task downloads the zip (or reuses the already-synced `github_docs` content), renames/footers the files, and pushes to SharePoint.
- **Upload**: Microsoft Graph `PUT /sites/{site-id}/drives/{drive-id}/root:/docs/path/file.txt:/content` — single call per file under 4 MB (all docs qualify). Auth is client-credentials against an Entra app registration; least-privilege is the **`Sites.Selected`** application permission, where a SharePoint admin grants the app access to just the one site rather than the whole tenant.
- **Credentials**: client ID/secret in encrypted `app_settings`, alongside the CHES and GitHub credentials, with a tab in `/settings/`.
- **Semantics**: one-way, idempotent mirror — upsert by path, prune anything no longer in the repo. Same wholesale-rebuild philosophy as `ical_publish_service.php`. Nightly cadence is plenty.
- **Registration**: standard four-step scheduler pattern (seed row in `database/schema.sql` + `tests/setup.sql`, `TASK_REGISTRY` entry in `includes/scheduler.php`, CLI script in `tools/` with the runtime guard).

**Fallback if Entra app registration is refused**: a Power Automate scheduled flow. LSApp publishes the converted docs at a URL (the `sync/` sub-app already publishes a JSON feed for LearningHUB), and a flow owned by a team member pulls them into the library using the standard SharePoint connector under that person's account — no app registration, and makers can usually create flows without OCIO involvement.

## SharePoint Site Setup Walkthrough

One site, one library, none of the homepage/web-part ecosystem — the agent only reads the document library. Steps 2, 8, and 10 are where tenant policy can stop things; everything in between is ten minutes of clicking. (Exact UI labels drift release to release, but the shape — create site → library → upload → permissions → agent knowledge — has been stable.)

1. **Get to SharePoint.** `office.com` (or `m365.cloud.microsoft`) signed in with IDIR → waffle menu → SharePoint. Ignore the start-page feed.
2. **Create the site.** Top left: **+ Create site**. If the button is absent, self-service site creation is disabled on the tenant — a site must be requested through the org's service request process. **Wall #1; no clicking around it.**
3. **Pick "Communication site", not "Team site".** A Team site creates a Microsoft 365 Group behind it (group mailbox, members-can-edit, Teams-attachable). A Communication site is just a site: owners edit, visitors read — exactly the shape for a read-only mirror. Choose the **Standard** (blank) template.
4. **Name it** (e.g., "LSApp Documentation") and edit the derived URL to something clean like `/sites/lsapp-docs` before finishing — the address is annoying to change later. Language: English (cannot be changed later). **Finish.**
5. **Ignore the homepage.** Templated hero images and news web parts; the agent never looks at it.
6. **Create the document library.** **+ New → Document library**, named `docs` — one word, lowercase, because the library name becomes the URL segment (`Shared%20Documents` is nobody's friend). Result: a clean knowledge-source URL, `https://<tenant>.sharepoint.com/sites/lsapp-docs/docs`.
7. **Upload test docs.** Hand-upload half a dozen `.md` files renamed to `.txt` (drag-and-drop works). The Graph sync job replaces this step later.
8. **Set permissions.** Gear → **Site permissions**. Owners = you; **Members = empty** (that's the read-only enforcement); Visitors → **Add members → Everyone except external users** for org-wide read, which matters because the agent only answers from files the asking user can read. If the tenant restricts that group, use a narrower group covering the audience — **wall #2, usually minor**. (Granting the sync app access happens later via the Graph `Sites.Selected` grant — an admin/API action, not in this UI.) Drop in a README noting the library is a GitHub mirror that gets overwritten.
9. **Wait for indexing, then verify.** New sites take minutes to a few hours to index. Check: search a distinctive phrase *from inside* one of the uploaded docs using the site's own search box. When the file comes back as a hit, the content is in the index Copilot grounds against.
10. **Wire it to an agent.** `m365.cloud.microsoft/chat` → **Agents** → **Create agent** → **Configure** tab → **Knowledge** → paste the library URL (knowledge-source URLs must be at most two levels deep, no query params — a site/library URL qualifies). Ask the test pane a question only the docs can answer; a cited `.txt` answer proves the whole chain. If **Create agent** isn't visible at all, agent creation is license- or admin-gated — **wall #3**, a conversation with whoever owns M365, not a clicking problem.

## Open Questions / Org-Side Dependencies

| Dependency | Check | Fallback |
|---|---|---|
| Agent Builder enabled + licensed for IDIR users | "Create agent" visible at `m365.cloud.microsoft/chat` | Copilot Studio agent on org capacity, if Studio is enabled |
| SharePoint self-service site creation | "+ Create site" visible on the SharePoint start page | Service request for a site |
| Entra app registration + `Sites.Selected` grant | OCIO/tenant-admin process | Power Automate scheduled flow pulling a published feed |
| "Everyone except external users" sharing allowed | Attempt in Site permissions | Narrower audience group |

## Related Assessments

- [`microsoft-graph-api-integration-2026-04-23.md`](./microsoft-graph-api-integration-2026-04-23.md) — earlier Graph integration groundwork
- [`teams-meeting-automation-bcgov-feasibility-2026-05-23.md`](./teams-meeting-automation-bcgov-feasibility-2026-05-23.md) — covers the same Entra app registration / BC Gov tenant approval terrain

## External References

- Agent Builder overview: <https://learn.microsoft.com/en-us/microsoft-365/copilot/extensibility/agent-builder>
- Add knowledge sources to declarative agents: <https://learn.microsoft.com/en-us/microsoft-365/copilot/extensibility/agent-builder-add-knowledge>
- Share and manage agents: <https://learn.microsoft.com/en-us/microsoft-365/copilot/extensibility/agent-builder-share-manage-agents>
- Agents for Microsoft 365 Copilot Chat: <https://learn.microsoft.com/en-us/copilot/agents>
- Agents admin guide: <https://learn.microsoft.com/en-us/copilot/microsoft-365/agent-essentials/m365-agents-admin-guide>
- Extend your agent with MCP (Copilot Studio): <https://learn.microsoft.com/en-us/microsoft-copilot-studio/agent-extend-action-mcp>
- Connect to an existing MCP server: <https://learn.microsoft.com/en-us/microsoft-copilot-studio/mcp-add-existing-server-to-agent>
- Add SharePoint as a knowledge source (Copilot Studio): <https://learn.microsoft.com/en-us/microsoft-copilot-studio/knowledge-add-sharepoint>
- Markdown files as SharePoint knowledge — known limitation: <https://techcommunity.microsoft.com/discussions/copilot-studio/copilot-studio--sharepoint-markdown--md-files-in-doc-libraries-supported-as-know/4517314>
- File formats supported by Microsoft 365 Copilot: <https://support.microsoft.com/en-us/topic/file-formats-supported-by-microsoft-365-copilot-1afb9a70-2232-4753-85c2-602c422af3a8>
- Graph: upload small files (driveItem PUT content): <https://learn.microsoft.com/en-us/graph/api/driveitem-put-content?view=graph-rest-1.0>
- `Sites.Selected` app-only access discussion: <https://learn.microsoft.com/en-us/answers/questions/5748254/accessing-a-sharepoint-document-library-with-micro>
