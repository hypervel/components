# AI: Getting Started

- [Introduction](#ai-introduction)
- [Adding AI to an Existing Application](#adding-ai-to-an-existing-application)
- [Building a New Agent](#building-a-new-agent)

<a name="ai-introduction"></a>
## Introduction

Hypervel offers two first-party packages for adding AI features to your application. You may use them on their own or together.

<div class="content-list" markdown="1">

- The [Hypervel AI SDK](/docs/{{version}}/ai-sdk) provides a unified API for providers such as OpenAI, Anthropic, and Gemini. Use it to build agents and their tools, generate images, transcribe audio, or create embeddings.
- [Hypervel MCP](/docs/{{version}}/mcp) lets AI clients such as ChatGPT and Claude interact with your application, and lets your agents call tools on external MCP servers.

</div>

<a name="adding-ai-to-an-existing-application"></a>
## Adding AI to an Existing Application

Start with the [AI SDK](/docs/{{version}}/ai-sdk) when you want to call models from your PHP code, whether you're summarizing documents, classifying support tickets, or answering questions against your own data.

To let AI clients read your application's data or take actions for your users, use [MCP](/docs/{{version}}/mcp) to expose tools, resources, and prompts. Your agents can also [connect to external MCP servers](/docs/{{version}}/mcp#client), such as GitHub or Linear, and use the tools those servers provide.

<a name="building-a-new-agent"></a>
## Building a New Agent

For a new agent, [create a Hypervel application](/docs/{{version}}/installation#creating-an-application), [install the AI SDK](/docs/{{version}}/ai-sdk#installation), and follow the [agent guide](/docs/{{version}}/ai-sdk#agents) to define its instructions and tools. If your application needs a web frontend and authentication, you may start from a [starter kit](/docs/{{version}}/starter-kits).
