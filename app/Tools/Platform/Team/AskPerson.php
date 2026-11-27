<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * An agent puts a question to a person, with the choices it can see. Without an assumption it waits for the answer; with
 * one it goes ahead on it now, and the person corrects it later if they answer differently.
 */
final class AskPerson implements FactoryTool
{
    public static function name(): string
    {
        return 'ask_person';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Team';
    }

    public function description(): string
    {
        return 'Ask the person a question only they can answer, when you are missing something you need and cannot find out with your tools: a choice between ways to go that changes what you build, or a fact only they know. NEVER ask the person to confirm what they just told you to do. When they say "add a member", "write the page" or "change X", do it now. Do not ask "do you want me to...?", and do not ask for a go-ahead: if a step needs a person\'s approval, the tool says so itself. Give the question and, when there are clear choices, up to 6 short options: the person picks one or writes their own answer. Make the question understandable on its own to someone who has not followed the work: in the question, say in plain words what each option would lead to, and which you recommend. The person may not be ready to decide and ask you to explain first: then answer in the conversation with what each option would do and a short example, act on none of them, and wait. The question stays open until they answer it on its card. Give assume, the answer you would pick, when what you do with it can be undone (work in your copy, a draft, a page): then you go ahead with it now, and the person corrects you if they answer differently. Leave assume out only when acting on a wrong guess could not be undone or would waste the whole job; then you wait. Without assume: say in one line what you asked, set your status with team_status to needs-person, and end your turn. The answer arrives later as a message that starts with "[Automatic message:". If the person dismisses the question, do not ask it again unless they say so. Ask one question at a time.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'question' => $schema->string()->description('The question, short and complete on its own.')->required(),
            'options' => $schema->array()->items($schema->string())->description('Up to 6 short choices. Leave out for an open question.'),
            'assume' => $schema->string()->description('The answer you go ahead with until the person answers. One of your options when you give options. Only when acting on it can be undone.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:500'],
            'options' => ['nullable', 'array', 'max:6'],
            'options.*' => ['string', 'max:120'],
            'assume' => ['nullable', 'string', 'max:300'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun) {
            throw new \RuntimeException('A subagent cannot ask the person. Report what you need in your result.');
        }

        $run = $context->stepRun?->workflowRun;
        $decision = FactoryOperations::for($context->factory)->decisionAsk(Actor::agent($context->agent), $input['question'], $input['options'] ?? [], $context->conversation, $run, $input['assume'] ?? null);

        if ($decision->assumed !== null) {
            return ['decision_id' => $decision->id, 'status' => 'pending', 'assumed' => $decision->assumed, 'message' => "The person has been asked. Go ahead now as if they answered \"{$decision->assumed}\", and say in your answer that you assumed it (question {$decision->id}). If they answer differently, ".($run ? 'a later step is told.' : 'you get a message.')];
        }

        return ['decision_id' => $decision->id, 'status' => 'pending', 'message' => $run
            ? 'The person has been asked, and the run waits for the answer. End this step now: it runs again with the answer.'
            : 'The person has been asked. Do not wait: end your turn. The answer arrives later as a message.'];
    }
}
