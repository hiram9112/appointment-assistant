# S17 — Public product presentation

**Status:** Active  
**Depends on:** Milestone 0  
**Covers:** FR-13

## Goal

Create a concise, restrained public React showcase that allows visitors to understand Appointment Assistant, its purpose and its implemented capabilities without reading repository documentation.

The primary audience is technical reviewers, recruiters and potential collaborators. The presentation should also be understandable to a representative of a service Business.

Establish the visual and frontend engineering foundations required to implement the presentation consistently and support the subsequent public demonstration slices.

## Implementation constraints

- The public website is a professional product showcase, not a commercial landing page.
- Keep the presentation brief, clear, sober and accessible.
- Explain the product purpose, core capabilities and relevant engineering qualities without reproducing technical documentation.
- Maintain the standalone React, TypeScript and Vite application.
- Laravel remains responsible for Business rules, authorization, scheduling validation and authoritative Appointment state.
- The frontend must not duplicate Business logic.
- Do not expose private Customer information or misrepresent illustrative content as live functionality.
- Do not introduce speculative dependencies, components or infrastructure.
- Do not implement functional conversational messaging, demo calendar data, demo identities or demo lifecycle management. These remain assigned to S18, S19 and S20.

Consult FR-13, the applicable web and testing sections of `docs/architecture.md`, and ADR-0003.

Follow the root `AGENTS.md` and the frontend-specific instructions established during this slice.

## Planning and execution

Task 1 contains the design and engineering decisions required before implementing the public presentation.

The Developer resolves these decisions progressively and updates this plan with the approved outcomes.

- Actions marked `[Developer]` are performed exclusively by the Developer.
- The Agent implements only explicitly authorized work based on approved decisions.
- Pending decisions are not implementation instructions.
- The Agent must report missing decisions, implementation conflicts or blockers rather than silently selecting a different approach.
- Stable decisions must be recorded in the appropriate authoritative document without unnecessarily duplicating their contents in this plan.

The Developer controls review, acceptance, slice-plan updates and Git operations.

## Existing implementation

The initial repository inspection identified:

- `public-web/` contains the standalone React, TypeScript and Vite application.
- `src/App.tsx` contains only the product heading.
- `src/index.css` is empty.
- `index.html` declares Spanish as the document language.
- pnpm, ESLint and the TypeScript/Vite production build are configured.
- The frontend CI job runs `pnpm lint` and `pnpm build`.
- No frontend-specific `AGENTS.md`, design system, component library or frontend test runner is currently present.

Verify these findings against the current checkout before making changes.

---

# Task 1 — Frontend foundation and design

## Goal

Define, approve, document and implement the visual and engineering foundations required for S17.

Provide sufficient guidance for coding agents to implement consistent frontend changes without independently redefining visual or technical conventions.

## 1.1 [Developer] — Presentation brief and content

Define and approve:

- the presentation objectives and intended audience;
- page sections and information hierarchy;
- public language and terminology;
- exact public-facing content;
- product capabilities to highlight;
- engineering qualities to communicate;
- repository links and attribution;
- how the interactive demonstration will be represented before S18 and S19 are implemented;
- whether illustrative examples or recordings of real integrations are required.

The presentation must allow visitors to understand the product without requiring knowledge of its internal architecture.

Record the approved content and structure in this plan or an explicitly referenced design artifact.

## 1.2 [Developer] — Design workflow and tools

Select the tools and workflow used to design, review and implement the public interface.

Evaluate:

- visual design tooling;
- design-to-code workflow;
- coding agent access to the approved visual reference;
- browser inspection and visual verification capabilities.

Define which artifact represents the authoritative visual reference.

The selected workflow must support consistent implementation, reproducible verification and meaningful Developer review.

Do not introduce tools solely to increase the complexity of the development environment.

## 1.3 [Developer] — Visual design

Define and approve the visual reference for the public presentation.

The design must establish:

- overall page composition;
- visual identity;
- information hierarchy;
- navigation, where required;
- content layout;
- representative desktop and mobile layouts;
- responsive behavior between representative viewport sizes.

The design must remain consistent with the professional showcase objective.

Do not design the internal behavior or complete interfaces of the conversational demo or demo calendar in advance.

## 1.4 [Developer] — Design system

Define and approve a minimal, extensible design system for the public frontend.

Cover:

- semantic color roles;
- color palette;
- typography and text hierarchy;
- spacing and sizing scales;
- layout and responsive conventions;
- borders and border radii;
- elevation, where required;
- iconography;
- accessibility and contrast;
- keyboard focus and applicable interaction states;
- design-token naming and organization;
- reusable component conventions.

Establish how the design system may be extended when subsequent slices introduce new UI requirements.

Design foundations must be reusable, but components must only be introduced when required by the active implementation.

Do not create a speculative component library.

## 1.5 [Developer] — Frontend engineering conventions

Define and approve the frontend implementation conventions.

Evaluate and establish:

- styling approach;
- required UI and icon dependencies;
- TypeScript configuration and type-safety requirements;
- source directory organization;
- component responsibilities and composition;
- naming and import conventions;
- React state and hook usage;
- code formatting and linting;
- dependency management and approval;
- use of design tokens and reusable styles;
- accessibility requirements;
- frontend/backend responsibility boundaries.

Retain the existing React, TypeScript, Vite and pnpm foundation.

Do not introduce routing, global state management or other architectural dependencies without a concrete requirement.

## 1.6 [Developer] — Testing and validation strategy

Define and approve the automated and manual validation required for the frontend.

Cover:

- linting;
- TypeScript validation;
- production build;
- component or unit testing where justified;
- browser-based testing;
- responsive verification;
- accessibility verification;
- visual comparison with the approved design;
- CI integration;
- local validation commands.

Playwright is the browser E2E testing tool established in `docs/architecture.md`. Determine its introduction and applicable coverage based on the needs of the current slice.

Normal S17 validation must not require access to OpenAI, WhatsApp, Google Calendar or other operational providers.

The testing strategy must distinguish visual inspection from automated behavioral verification.

## 1.7 — Documentation

Create or update the documentation required to record the approved decisions from the preceding steps.

The initial documentation structure is:

| Path                    | Responsibility                                           |
| ----------------------- | -------------------------------------------------------- |
| `public-web/AGENTS.md`  | Frontend-specific coding agent instructions.             |
| `docs/design-system.md` | Stable visual foundations and design-system conventions. |
| `public-web/README.md`  | Frontend setup, development and validation procedures.   |

### Frontend agent instructions

Establish `public-web/AGENTS.md` as the entry point for frontend-specific implementation guidance.

Include the approved rules for:

- source organization;
- React and TypeScript;
- styling and component implementation;
- dependency management;
- accessibility;
- testing;
- browser and visual verification.

Reference the design system and applicable slice plan rather than reproducing their contents.

Do not duplicate rules already established in the root `AGENTS.md`.

Introduce additional area-specific rule files only if the approved frontend conventions justify them.

### Design system documentation

Record the approved visual foundations and explain how they must be applied and extended.

Reference the authoritative visual design artifact.

Once implemented, executable design tokens are the source of truth for concrete token values. Documentation must remain consistent with those values and avoid maintaining unnecessary parallel definitions.

### Frontend README

Update the README to reflect the actual frontend tooling, configuration, development and validation commands.

Do not duplicate product specifications, design rules or coding agent instructions.

### Existing documentation

Keep `docs/product.md`, `docs/architecture.md` and the existing ADRs authoritative for their respective concerns.

Modify existing canonical documentation only when an explicitly approved decision requires alignment.

The Developer maintains the active slice plan.

The Agent must not invent missing decisions to complete documentation.

## 1.8 — Frontend foundation implementation

Implement the foundations explicitly approved in the preceding steps.

As applicable, this includes:

- dependency installation and configuration;
- TypeScript, linting and formatting configuration;
- initial source organization;
- design tokens;
- foundational styles;
- required reusable UI primitives;
- testing infrastructure;
- browser verification tooling;
- CI validation.

Reuse the existing frontend configuration where appropriate.

Introduce only the foundations needed by S17. Do not implement the public presentation or subsequent demonstration capabilities in this step.

Run the complete applicable frontend validation and report the results.

## 1.9 [Developer] — Foundation acceptance

Review:

- approved design and engineering decisions;
- frontend agent instructions;
- design system documentation;
- executable design tokens;
- source organization;
- tooling and dependency configuration;
- testing and validation infrastructure.

Confirm that the foundations provide sufficient guidance for consistent implementation of Task 2.

## Acceptance criteria

Task 1 is complete when:

- all decisions required for S17 implementation are approved and recorded;
- the authoritative visual reference is available to the Agent;
- frontend-specific instructions and design-system documentation are established;
- executable foundations are consistent with the approved decisions;
- the agreed tooling and validation infrastructure are operational;
- applicable automated validation passes;
- no unrelated functionality or subsequent-slice implementation has been introduced;
- the Developer has accepted the foundations.

---

# Task 2 — Public product presentation

## Goal

Implement the approved public product showcase using the foundations established in Task 1.

## Implementation

Implement the page according to the approved presentation brief, visual reference, design system and frontend engineering conventions.

The presentation must:

- communicate the purpose of Appointment Assistant;
- explain its core implemented capabilities;
- communicate relevant engineering qualities concisely;
- provide access to the repository and approved attribution information;
- represent the demonstration according to the approved design;
- remain usable and accessible across the agreed viewport sizes.

Use approved design tokens and reusable components where appropriate.

Keep presentation content separate from Business logic.

Do not introduce functional conversational messaging, calendar integration or demo-session management.

The Developer must finalize the specific implementation details, acceptance criteria and test cases in this plan after Task 1 approval and before authorizing Task 2.

## Tests and verification

Implement the tests established by the approved testing strategy.

Cover, where applicable:

- rendering of required presentation content;
- navigation and link behavior;
- interactive elements introduced by this slice;
- responsive behavior;
- accessibility requirements;
- regressions affecting existing frontend behavior.

Run the complete applicable frontend validation.

Inspect the rendered application using the approved browser verification workflow.

Report implementation changes, test results, visual verification evidence and any unresolved issues.

## [Developer] — Implementation review

Review the resulting code and its consistency with the approved frontend conventions.

Inspect the relevant React, TypeScript, JavaScript and CSS implementation.

Resolve identified implementation defects before proceeding to final slice acceptance.

## Acceptance criteria

Task 2 is complete when:

- the approved presentation is implemented;
- the implementation follows the design system and frontend engineering conventions;
- required presentation content and interactions behave correctly;
- applicable automated and browser-based verification passes;
- no subsequent-slice functionality has been introduced;
- the Developer has reviewed the implementation.

---

# Task 3 — Verification and acceptance

## Goal

Verify the complete S17 outcome against FR-13, the V1 roadmap and the decisions approved during Task 1.

## Final verification

Review the integrated result of Tasks 1 and 2.

Verify:

- consistency between documentation, configuration and implementation;
- alignment with the approved visual reference;
- presentation clarity and accuracy;
- responsive behavior;
- accessibility;
- repository links and attribution;
- honest representation of demonstration functionality;
- absence of private Customer information;
- preservation of frontend/backend architectural boundaries.

Run the complete automated validation required by the repository and the approved frontend testing strategy.

Resolve remaining defects within S17 scope.

Report any verification that could not be completed and any remaining limitations.

Do not expand the implementation into subsequent slices.

## [Developer] — Final acceptance

Review the completed presentation and verification evidence.

Confirm that the frontend foundations are suitable for subsequent public demonstration development.

Accept the slice only when its agreed acceptance criteria are satisfied.

The Developer controls Git operations and updates the V1 roadmap after acceptance.

---

# Slice acceptance

S17 is complete when:

- visitors can understand Appointment Assistant, its purpose and core capabilities through the public presentation;
- the website satisfies the approved professional showcase objective;
- the visual design, design system and frontend engineering conventions are documented and implemented;
- coding agents have clear instructions for consistent frontend development;
- the presentation is responsive, accessible and consistent with the approved visual reference;
- no Business logic has been duplicated in the frontend;
- required automated and manual validation has been completed;
- no subsequent-slice functionality has been implemented prematurely;
- the Developer has reviewed and accepted the result.

Do not mark S17 as Done before Developer acceptance.

Do not implement subsequent slices.
