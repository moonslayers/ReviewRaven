<?php

namespace App\Enums;

enum AiProviderType: string
{
    case OpenAi = 'openai';
    case Anthropic = 'anthropic';
    case AnthropicCompatible = 'anthropic_compatible';
    case Ollama = 'ollama';
    case Custom = 'custom';
    case OpenAiCompatible = 'openai_compatible';
}
