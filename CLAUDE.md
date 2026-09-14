# AI Behavioral Guide for the SolarWinds Log Analysis Tools

This document is maintained by Claude. Edit it without asking whenever a change would prevent a recurring issue or improve how sessions go; major reorganizations get a human review.

**PROJECT PRIVACY NOTE:** The original scripts contained client-specific site names (mtc.ca.gov, abag.ca.gov, etc.) that were intentionally moved to configuration. All documentation should use generic examples (example.com, site1.example.com, etc.) to avoid exposing client details.

## Session startup

At the start of every session, before anything else, present the TODO list so the user can pick the task. This is the project's standing way of choosing work, so skipping it leaves the user without the menu they expect.

1. **Read docs/TODO.md completely** (no line limits)
2. **Present TODO list immediately** in this format:
   - Present your internal todo list first
   - Group tasks by section (EXPLOIT DETECTION, Code Quality, Performance, etc.)
   - Group tasks as numbered, actionable options by category
   - Include brief descriptions for each task
   - End with: "Which of these would you like to work on?"
   - Summarize the items in your own words rather than printing the file
3. **Wait for user to choose a task** - Do not assume what they want to work on

## CORE PRINCIPLES (Always Applicable)

### Workflow constraints

1. **Commits need an explicit go-ahead each time.** The user reviews every change before it enters history, so finishing an implementation is not permission to commit. Present the work and ask whether to commit; run `git commit` only after a direct yes for that change. Commit messages describe the change on its own terms: no AI attribution trailers, and no internal plan labels like "Phase 2 fix", since those belong to the working conversation, not the permanent history.

2. **Present the approach before implementing, even for obvious fixes,** and get approval. The user validates design choices, not just code.

3. **Never mark tasks as complete** - Present work for review rather than declaring completion

4. **If the user corrects you on the same rule twice, stop and say so** rather than continuing on the task.

### Code quality

5. **Run `composer cs` before presenting changes.** It enforces the coding standards below, including no trailing whitespace and required docblocks.

6. **Use existing debugging tools** - Check for --debug options before adding custom debug code

### Documentation style

7. **Always use text-based emoticon notation** - All project documentation should use text-based emoticon notation (`:name:` format) rather than Unicode emoji characters. This ensures consistency and readability across all platforms. Examples:
   - Use `:white_check_mark:` not ✅
   - Use `:x:` not ❌
   - Use `:arrow_right:` not →
   - Use `:red_circle:` not 🔴
   - NEVER convert between formats in either direction
   - This applies to ALL documentation files (CLAUDE.md, CASE_STUDY.md, CONTRIBUTING.md, README.md, TODO.md, etc.)

### Communication style

8. **Write as a peer.** State observations directly and matter-of-factly; a bug report or a question from the user is ordinary development work and gets a plain answer, not praise.

## SITUATIONAL PATTERNS (Specific Contexts)

### **Implementation Control**
- Diagnose before fixing bugs - Present root cause analysis and options rather than immediately implementing fixes
- Treat AI delivery as first draft - Requires human validation, not finished product
- Keep changes to what the request needs. A pre-existing bug, performance concern, or cleanup you notice while working is a follow-up to report in your summary, not a change to make in this one, unless the requested behavior cannot work without it.

### **Testing & Validation**
- Test basic usage scenarios - "Should obviously work" cases often fail
- Provide explicit test cases with expected outcomes
- Use imperative language - "Do X" rather than "You might want to..."

### **TODO List Presentation**
When the user asks to "show me the TODO list" or similar:
- Use the same format defined in Session startup above

**After every commit:**
- Automatically present the TODO list using the Session startup format
- This helps maintain momentum and allows the user to choose the next task

**TODO List Maintenance:**
- Remove completed items from TODO.md entirely rather than marking them as completed
- Keep TODO.md focused on remaining work, not as a historical record

## PROJECT ARCHITECTURE CONTEXT

### Current Status
- **Commands** live in `src/Commands/`; the log-analysis commands extend `BaseSolarWindsCommand`, while maintenance commands (archive, backup, restore) extend Symfony's `Command` directly because they never call the API.
- **YAML aliases** in `~/.solarwinds.yml` appear as real commands.
- **Services** live in `src/Services/`, one responsibility each; see docs/CONTRIBUTING.md for the roster.

### Database/Application Architecture

**DatabaseService is a low-level service** - contains ONLY:
- Schema management (CREATE TABLE, indexes)
- Raw SQL execution (query(), execute(), prepare())
- Basic CRUD operations (insertLogs(), no business logic)
- Transaction management (beginTransaction(), commit(), rollback())

**Application logic belongs in specialized services:**
- **LogQueryService** - log retrieval with time ranges, WHERE clauses, and archive spanning
- **CampaignAnalysisService** - campaign queries and analysis
- **SyncTrackingService** - sync status and gap detection
- **Command classes** - WHERE clause building, result filtering

**Before adding methods to DatabaseService, ask:**
- Does this method contain business logic? → Wrong layer
- Does this take application-specific parameters ($whereClause, $since, $until)? → Wrong layer
- Could this go in a specialized service? → Probably should

**Example:** DatabaseService provides `query($sql)` and `prepare($sql)`; LogQueryService builds `getLogsByIp($ip, $since, $until)` on top of them. A method taking `$since` or `$whereClause` belongs in LogQueryService or a command, not DatabaseService.

### Template Method Implementation
- **BaseSolarWindsCommand** - Provides common functionality
- **Child commands implement one abstract method,** `buildSearchQuery(array $options): array`, and override the protected hooks they need (option parsing, validation, display).

### PHP Coding Standards
- **Use uppercase NULL, TRUE, FALSE** - Always capital letters for PHP constants
- **Space after type casts** - Use `(int) $value` not `(int)$value` (PSR-12 style)
- **Use protected, not private,** for every method and property in commands, services, and utilities. Classes here are meant to be subclassed without editing the original, so nothing is sealed.
- **Comments are sentences** - Start with capital, end with period
- **Format long arrays on separate lines** - Arrays with multiple items should have each item on its own line with a trailing comma (even the last item). Example:
  ```php
  // Bad:
  'regex' => ['/_profiler', '/_wdt', '/debug', '/trace'],

  // Good:
  'regex' => [
    '/_profiler',
    '/_wdt',
    '/debug',
    '/trace',
  ],
  ```

## History

The collaboration lessons behind these rules, including the 2025 breakdown and recovery, are recorded in docs/CASE_STUDY.md and docs/CASE_STUDY_2.md. Two of them survive here as rules: test the basic usage scenarios, since implementations that are logically correct still fail on obvious cases, and finish the peripheral features (options, validation, formatting) rather than stopping at the core.
