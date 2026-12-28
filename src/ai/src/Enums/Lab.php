<?php

declare(strict_types=1);

namespace Hypervel\Ai\Enums;

enum Lab: string
{
    case Anthropic = 'anthropic';
    case Azure = 'azure';
    case Bedrock = 'bedrock';
    case Cohere = 'cohere';
    case DeepSeek = 'deepseek';
    case ElevenLabs = 'eleven';
    case Gemini = 'gemini';
    case Groq = 'groq';
    case Jina = 'jina';

    // Laravel Cloud is intentionally excluded from the supported providers.
    case Mistral = 'mistral';
    case Ollama = 'ollama';
    case OpenAI = 'openai';
    case OpenAICompatible = 'openai-compatible';
    case OpenResponses = 'open-responses';
    case OpenRouter = 'openrouter';
    case TypeSafe = 'typesafe';
    case VoyageAI = 'voyageai';
    case xAI = 'xai';
}
