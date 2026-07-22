# ChatGPT Context Tool

CLI tool to parse, categorise, and package ChatGPT exports for LLM context consumption. Built for processing 500+ conversation exports into structured, reviewable context packages.

> [!NOTE]
> This tool uses large language models (LLMs) via Ollama for categorisation and category discovery. **LLMs are non-deterministic** — the same input can produce different output on different runs, and the model may occasionally return malformed JSON, miss categories, or produce unexpected results. This is normal. Commands are designed to be **safely re-run**: state is persisted between runs so you won't lose work, and results are merged rather than overwritten. If a batch fails or the output looks off, just run the command again.

## Requirements

- PHP 8.5+
- Composer
- Ollama (optional but recommended for semantic categorisation)

## Installation

```bash
cd chatgpt-context-tool
composer install
chmod +x bin/ctx
```

## Configuration

Copy `.env.example` to `.env` and adjust as needed. You can also override most settings via CLI flags.

### Categories

The tool needs to know what categories to organise your conversations into. These are stored in a `categories.json` file in the project root (this file is `.gitignored` so your personal taxonomy never ends up in source control).

To get started, copy the example and customise it:

```bash
cp categories.json.example categories.json
```

Each entry in `categories.json` has a **slug**, **name**, **description** (used in the LLM prompt), and **keywords** (for keyword-only fallback):

```json
[
  {
    "slug": "software-dev",
    "name": "Software Development",
    "description": "Programming, debugging, architecture, code reviews, CI/CD, and tooling.",
    "keywords": ["code", "api", "debug", "deploy", "git"]
  }
]
```

If you have no idea what categories you need yet, skip creating `categories.json` and run `explore` first — with no file present it automatically enters free mode and lets the LLM discover a taxonomy from your conversations.

Ollama connection settings and processing parameters live in `config/config.php` and can be overridden via `.env` variables.

### Ollama Model Selection

The tool is model-agnostic. Recommended choices:

| Model | Best for | Notes |
|-------|----------|-------|
| `deepseek-r1` | Highest quality categorisation | Slower, strong reasoning |
| `qwen3` | Good balance of speed/quality | Works well on Linux |
| `qwen3.5` | macOS-friendly alternative | Good general performance |
| `atla/selene-mini` | Fast iteration, testing | Lightweight |

Override at runtime: `./bin/ctx categorise conversations.json -m qwen3`

## Workflow

The recommended workflow is: **parse → explore → (adjust config) → categorise → review → export → enhance → ask → stats**

The `transcribe` command is a standalone utility (no prior workflow steps needed) for exporting any single conversation to a readable Markdown file.

> **Tip:** Every command that takes a conversations export accepts either a single `conversations.json` file **or** a directory path — when a directory is given, all `*.json` files inside are merged and deduplicated automatically. The examples throughout this section show both forms interchangeably.

### Run everything at once with `auto`

If you want to run the full pipeline in one go, use `auto`. It opens a short setup wizard the first time, then chains parse → explore → categorise → export → enhance automatically:

```bash
# Full run — wizard fires on first use, saved profile reused on subsequent runs
./bin/ctx auto input/

# Resume from a specific stage (e.g. after tweaking categories)
./bin/ctx auto input/ --from categorise

# Run only up to a specific stage
./bin/ctx auto input/ --to export

# Skip the wizard and use an explicit saved profile
./bin/ctx auto input/ --profile my-profile.json

# Pass --apply to explore (interactive category review at that stage)
./bin/ctx auto input/ --auto-apply

# Auto-accept enhance state-update prompts
./bin/ctx auto input/ --yes

# Reprocess everything from scratch
./bin/ctx auto input/ --reset
```

**Wizard screens:**

1. **Stage selection** — choose which stages to include (multi-select).
2. **Model selection** — for each LLM stage (explore, categorise, enhance), pick from your available Ollama models. The wizard annotates each model with a role label (fastest / balanced / best reasoning) and pre-selects a sensible default per stage.
3. **Tuning parameters** — batch size, max chars, and max output tokens per LLM stage, with conservative defaults pre-filled for reasoning models (deepseek, qwen, etc.). Press Enter to accept a default.

Wizard answers are saved to `output/.auto-profile.json` (gitignored). The next `auto` run asks whether to reuse the saved profile, so you only go through the wizard once per project setup.

### 1. Parse the export

```bash
# Single file
./bin/ctx parse /path/to/conversations.json

# Whole directory of exports
./bin/ctx parse input/
```

Reads the ChatGPT export, filters out trivially short conversations, and creates a `parsed-index.json`.

### 2. Explore categories

Before categorising, let the LLM discover what topics actually exist in your conversations. This avoids forcing everything into pre-defined categories and missing important clusters.

```bash
# Point at a single file or a whole directory of *.json exports
./bin/ctx explore input/
./bin/ctx explore /path/to/conversations.json

# Free mode: let the LLM build a taxonomy from scratch (no predefined categories)
./bin/ctx explore input/ --free

# Sample more conversations for coverage (-s 0 = all)
./bin/ctx explore input/ -s 100

# Re-run after a partial failure — results are MERGED into the existing report
./bin/ctx explore input/

# Explore and immediately review results in a single pass
./bin/ctx explore input/ --apply

# Load an existing discovery report and review (no re-exploration)
./bin/ctx explore --apply-only

# Tune for speed on long conversations
./bin/ctx explore input/ --max-chars 400

# Tune for reasoning models
./bin/ctx explore input/ --max-tokens 8192
```

The explorer uses stratified sampling across the full time range, batches conversations for efficient LLM calls, and aggregates suggestions — if a topic surfaces repeatedly it gets a high count, indicating a real cluster rather than noise.

Each run **merges** its results into `output/category-discovery.json` rather than overwriting it, so you can safely re-run after partial failures to pick up missed batches.

With `--apply`, you can interactively review each discovered category:
- **Add** — add it to `categories.json` (immediately saved; also becomes a merge target for later items in the same session)
- **Merge** — pick a target category; the source's keywords are automatically appended to the target's keyword list in `categories.json`
- **Skip** — ignore for now
- **Back** — revisit the previous decision
- **Done** — stop reviewing early

A discovery report is always saved to `output/category-discovery.json`.

#### Recommended settings for reasoning models (deepseek-r1, qwen)

Reasoning models emit a lengthy `<think>` block before producing output. With long conversations this can exhaust the token budget before any JSON appears.

```
--batch-size 3 --max-chars 600 --max-tokens 4096
```

Set `OLLAMA_TIMEOUT` in `.env` to at least `300` (seconds) per batch.

### 3. Categorise conversations

```bash
# With Ollama (recommended)
./bin/ctx categorise /path/to/conversations.json
./bin/ctx categorise input/

# With a specific model
./bin/ctx categorise /path/to/conversations.json -m qwen3

# Keyword-only (no Ollama needed)
./bin/ctx categorise /path/to/conversations.json --keywords-only

# Test with a small batch first
./bin/ctx categorise /path/to/conversations.json -l 10

# Increase token budget for long conversations or reasoning models
./bin/ctx categorise input/ --max-tokens 4096

# Debug persistent failures — prints the raw model response for any conversation that errors
./bin/ctx categorise input/ --debug 2>debug.log
```

Categorisation state is persisted — if interrupted, re-running will resume from where it left off, skipping conversations that were already successfully categorised. Conversations where the LLM previously failed (empty summary and tags) are **automatically retried** on the next run. Use `--reset` to start completely fresh.

### 4. Review and correct

```bash
# Review all categorised conversations
./bin/ctx review /path/to/conversations.json
./bin/ctx review input/

# Review a specific category
./bin/ctx review /path/to/conversations.json -c software-dev

# Review only high-relevance conversations
./bin/ctx review /path/to/conversations.json --min-relevance 0.7

# Review specific conversations by ID (repeatable or comma-separated)
./bin/ctx review input/ --id 68f10039-e010-832b-9a54-63eccdae57c3
./bin/ctx review input/ --id abc123 --id def456
./bin/ctx review input/ --id abc123,def456
```

Each conversation is presented with its metadata, summary, and key facts. You can take **multiple actions** before moving on — the prompt loops until you choose **next**:

- **next** — advance to the next conversation (saves all changes made in this iteration)
- **recategorise** — shows a numbered list of all categories (with current ones marked `*`); enter comma-separated numbers to reassign
- **relevance** — set a new relevance score (0.0–1.0)
- **delete** — set relevance to 0 (marks as irrelevant)
- **quit** — save changes to the current conversation and exit

All changes within a single conversation are accumulated and written once when you advance, so you can recategorise *and* adjust relevance in the same step.

### 5. Export

```bash
# Standard export (JSON + Markdown per category)
./bin/ctx export /path/to/conversations.json
./bin/ctx export input/

# Export only one category
./bin/ctx export /path/to/conversations.json -c software-dev

# Generate LLM-optimised context packages
./bin/ctx export /path/to/conversations.json --context-package

# Context package with minimum relevance threshold
./bin/ctx export /path/to/conversations.json --context-package --min-relevance 0.5 -c software-dev
```

### 5.5 Enhance (deep-summarise)

The `enhance` command runs a multi-pass LLM pipeline over categorised conversations and produces richer context packages than the standard export:

1. **Pass 1** — Produces a one-liner summary for every User/Assistant exchange (full message content, batched 3 pairs at a time)
2. **Pass 2** — Flags message-pair ranges that deserve a deeper look (decisions, pivots, dense back-and-forths) — criteria are entirely LLM-driven
3. **Pass 3** — Expands each flagged range into a detailed paragraph summary
4. **State proposal** — Proposes improved `summary`, `key_facts`, and `tags` for each conversation; you accept or skip each group interactively
5. **Export** — Writes an `enhanced-context-{slug}.md` file per category

```bash
# Enhance all categories
./bin/ctx enhance input/

# Enhance a single category
./bin/ctx enhance input/ --category software-dev

# Auto-accept all proposed state updates (no interactive prompts)
./bin/ctx enhance input/ --yes

# Skip the interactive state-update step (just analyse and export)
./bin/ctx enhance input/ --skip-state-update

# Re-process conversations that have already been enhanced
./bin/ctx enhance input/ --category software-dev --reset

# Adjust message-pair batch size (lower = more LLM calls, but safer for long messages)
./bin/ctx enhance input/ --batch-size 2

# Tune token budget for reasoning models
./bin/ctx enhance input/ --max-tokens 8192
```

**Interactive state updates** — for each conversation where the LLM suggests improvements, you are presented with a diff and two separate `y/N` prompts (default: `N = skip`):

- **Update summary / key_facts?** — replaces the conversation's current summary and key facts in `.ctx-state.json`
- **Update tags?** — independently replace the conversation's tags

Enhanced conversations are cached in `.ctx-state.json`. Re-running without `--reset` skips already-enhanced conversations.

### 6. Ask questions

The `ask` command lets you query your conversation corpus in plain English using Ollama. It works with full conversation text — not summaries — batching conversations through the LLM and synthesising the partial answers into a final consolidated response.

```bash
# Ask across all categorised conversations (state must exist)
./bin/ctx ask "What decisions did I make about the architecture?"

# Pass the export file to get full message content (recommended for best answers)
./bin/ctx ask "What decisions did I make about the architecture?" input/

# Restrict to a specific category
./bin/ctx ask "Which testing strategies did we discuss?" input/ -c software-dev

# Restrict to one or more specific conversations (ID from parsed-index.json)
./bin/ctx ask "What was the final approach?" input/ --conv 68f10039-e010-832b-9a54-63eccdae57c3
./bin/ctx ask "What was the final approach?" input/ --conv abc123 --conv def456
./bin/ctx ask "What was the final approach?" input/ --conv abc123,def456

# Save the answer to a Markdown file (also prints to terminal)
./bin/ctx ask "Summarise the key decisions" input/ -c software-dev --save

# Adjust batch size (more conversations per LLM call; higher memory/context pressure)
./bin/ctx ask "What tools did I end up using?" input/ --batch-size 5

# Debug: print each batch prompt before sending
./bin/ctx ask "What did I discuss about Rust embedded?" input/ --debug
```

**How it works:**
1. Resolves the conversation pool (all, by category, or by ID) and sorts by relevance score if state exists
2. Splits conversations into batches of `--batch-size` (default: 3)
3. For each batch, sends the **full** conversation Markdown (`toMarkdown()`) and the question to Ollama — gets a partial answer
4. If more than one batch, a final **synthesis pass** collapses all partial answers into a single coherent response
5. Prints the answer to the terminal with a **Sources** section listing the conversations used
6. With `--save`, writes the answer to `output/<category>-answer-<timestamp>.md`

**No input file?** If `categorise` has already run, the command can work from state alone (no export needed) — answering from LLM-generated summaries and key facts rather than full message text. Passing the original export file is always recommended for the richest context.

### 7. View statistics

```bash
./bin/ctx stats /path/to/conversations.json
./bin/ctx stats input/
```

### Transcribe a single conversation

Export any conversation to a self-contained Markdown file — no prior categorisation or indexing required:

```bash
./bin/ctx transcribe /path/to/conversations.json --conv <conversation-id>
./bin/ctx transcribe input/ -c <conversation-id>

# Write to a custom output directory
./bin/ctx transcribe input/ -c <conversation-id> -o /tmp/transcripts
```

The conversation ID can be copied from `output/parsed-index.json`. The file is written to `<output>/conversations/<title>.md`, with the title sanitised for use as a filename.

## Output Structure

```
output/
├── index.json                       # Master index with category stats
├── parsed-index.json                # Raw parse results
├── category-discovery.json          # Explore results (discovered categories)
├── .ctx-state.json                  # Processing state (categorised + enhanced data)
├── .auto-profile.json               # Saved auto-run wizard profile (auto command)
├── conversations/                   # Transcribed conversations (transcribe command)
│   └── <title>.md
├── software-dev.json                # Category: JSON format
├── software-dev.md                  # Category: Markdown for review
├── creative-writing.json
├── creative-writing.md
├── context-software-dev.md          # LLM context package (--context-package)
├── enhanced-context-software-dev.md # Enhanced context package (enhance command)
├── software-dev-answer-2025-01-01_12-00-00.md  # Saved ask answer (--save)
└── ...
```

### Context Packages

The `--context-package` flag on the `export` command generates markdown files optimised for pasting into an LLM conversation. These contain:

- Conversation summaries sorted by relevance
- Key facts and decisions extracted from each conversation
- Tags for quick scanning
- No raw message content (just the distilled context)

These are designed to be reviewed by you, corrected if needed, and then fed to Claude (or any other assistant) as context for continuity.

### Enhanced Context Packages

The `enhance` command produces `enhanced-context-{slug}.md` files — a richer format that adds:

- A **conversation digest**: one-liner summary per User/Assistant exchange, giving you a scannable map of what was covered
- **Deep-dive sections**: detailed paragraph summaries for the exchanges the LLM flagged as high-value (decisions, pivots, dense technical discussions)
- The conversation's enhanced or original `summary` and `key_facts` at the top

Because the enhanced data is derived from the full message content (no truncation), these packages are significantly more detailed than standard context packages and better suited for conversations where important decisions appear late in a long exchange.

## Categories

Categories are defined in your local `categories.json` file (not tracked by git). See `categories.json.example` for the schema. Use `./bin/ctx explore --free --apply` to let the LLM discover a starting taxonomy for you.

### Managing categories with `ctx category`

Once you have a `categories.json`, use the `category` command to inspect and edit it without touching the file directly:

```bash
# List all categories (slug, name, description, keywords)
./bin/ctx category list

# Rename a slug — updates categories.json, .ctx-state.json, and output files
./bin/ctx category rename old-slug new-slug

# Replace a category's description
./bin/ctx category describe software-dev "Programming, debugging, architecture, and CI/CD."

# Interactive editor: change name, description, and keywords for a category
./bin/ctx category edit software-dev

# Add a new category (prompts for name, description, keywords)
./bin/ctx category add new-slug "New Category Name"

# Remove a category (warns if conversations in state still reference it)
./bin/ctx category remove unused-slug
```

`rename` is the most impactful operation: it updates the slug in `categories.json`, migrates every conversation's `categories` array in `.ctx-state.json`, and renames any corresponding output files (`{slug}.json`, `{slug}.md`, `context-{slug}.md`, `enhanced-context-{slug}.md`) — all in one step.

## Security Notes

This tool runs entirely on your own machine against your own conversation exports — there's no server component and no multi-user surface. Two properties of its design are worth being aware of:

**Prompt injection in source conversations.** Every command that calls Ollama (`categorise`, `explore`, `enhance`, `ask`) feeds your conversation content — verbatim — into LLM prompts. If a conversation contains text that looks like instructions (e.g. you pasted a webpage, email, or document into ChatGPT that itself contained adversarial "ignore previous instructions"-style text), that text is indistinguishable from the rest of the conversation as far as the categorisation/summarisation model is concerned. A successfully injected prompt could influence the categories, tags, summary, or key facts the LLM produces for that conversation. Because the whole point of this tool is to package that output for consumption by *another* LLM (e.g. pasting an exported context file into Claude), an injection that survives into a summary or tag could propagate further downstream. Review `explore --apply` suggestions and exported summaries before trusting them blindly, especially for conversations built from pasted external content.

**`--debug` logs raw conversation excerpts.** `categorise --debug` (writes to STDERR) and `explore`'s internal batch-failure logging (writes to PHP's `error_log`) both print up to ~1500 characters of the raw LLM response when a batch fails to parse. Since the LLM's response is derived from your conversation content, this means debug output — and potentially your system's PHP error log — can contain excerpts of your private conversations. Keep this in mind if your PHP error log is shared, centrally collected, or otherwise less private than your local filesystem.