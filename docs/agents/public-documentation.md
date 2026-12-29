# Writing public Hypervel documentation

Write for an agent that may read only the opening lines or one search result before writing code. Give it the shortest reliable path to a correct, efficient implementation. Keep the same Markdown readable on the website.

## Write every page from scratch

Design each page around the tasks an agent needs to complete with the current framework. When replacing inherited docs, start with a blank page, even for unchanged APIs. Derive the structure, rules and examples from the implementation, tests and real callers. Check older docs afterwards for missed use cases. Verify those against the code and write them afresh. Never copy old outlines, prose, tables or examples.

Preserve license notices. Credit ported code once on the relevant package page, in fresh wording.

## Organize by task

- Keep one flat, versioned Markdown source in `src/docs/` for agents and the website. Keep examples and links current in the same PR as the API.
- Give each domain an entry page that explains when to use it, shows the default approach and links directly to distinct tasks. Use a shared filename prefix, such as `database.md` and `database-transactions.md`. Match filenames, page titles and sidebar terms. Titles must make sense outside the sidebar.
- Split when a task has its own decisions and a reader can finish it without the rest of the page. Keep choices that must be compared together. Let the task determine page length.
- Give each rule one home. Link to the exact section from other tasks. Keep `documentation.md` in its existing sidebar format. Use versioned links such as `/docs/{{version}}/database`. Check incoming links and the site renderer before changing anchors or removing contents lists.

## Put decisions first

Use this order and consistent headings where they help. Omit empty or obvious sections.

1. **Title and introduction.** In one or two sentences, identify the task and when to choose this feature.
2. **Key rules.** Before long examples or tables, name the entry point, what to inject and the constraints that affect the whole page. State relevant defaults, ownership, failure behavior and what survives a request, job or coroutine.
   - **Performance.** Consider cost on every feature page. Use a prominent bullet here for page-wide guidance, such as when a connection stays occupied. Put operation-specific costs beside the call. Give a distinct tuning task its own heading and link it here if it affects the initial choice.
3. **API choices.** Use compact tables to compare results, side effects, errors, configuration defaults or driver support. Include only facts that help the caller decide. Leave full signatures to the generated API reference.
4. **Task headings.** Name the action and include the searchable API name where useful. Make each section usable on its own. Give the recommended pattern, the conditions that change it and the consequence of a realistic mistake beside the operation.
5. **Testing and related pages.** Show how to verify non-obvious behavior with the relevant assertion, diagnostic or command. Link to related tasks only when they help the next decision.

## Choose examples carefully

- Show one supported pattern for each distinct need. Add code when it teaches wiring, correctness, concurrency or a performance choice. Skip examples that merely repeat a signature.
- When wiring matters, show real imports, types and constructor injection. Keep short fragments on the same injected receiver and identify its type locally. Omit repeated class scaffolding.
- Describe supported Hypervel behavior directly. Show only correct code. Keep Laravel comparisons in the porting guide. Cut marketing, general programming lessons, narration of visible code and repetition.
- State the conditions behind costs such as query counts, memory retention, batching and lock duration. Give the action that avoids unnecessary work. Back performance claims with evidence.

## Check before publishing

Verify behavior against source and tests. Check complete examples against tested fixtures with the existing analyzer. Review fragments in context. Align examples, skeletons and generated code. Check the changed navigation and links.

Read the opening and a task section separately. Can an agent choose the right API from the opening and use it safely and efficiently from the section without guessing? Fix missing context where the decision happens.
