<?php

namespace ManualsChatbot\Services;

use InvalidArgumentException;
use ManualsChatbot\Contracts\ChatProvider;
use ManualsChatbot\Data\Answer;
use ManualsChatbot\Data\CorpusScope;
use ManualsChatbot\Data\Evidence;
use Throwable;

final class Assistant
{
    public function __construct(
        private readonly ManualRepository $manuals,
        private readonly Settings $settings,
        private readonly ChatProvider $chat,
        private readonly PackageDatabase $database,
    ) {}

    /** @param array<mixed> $history */
    public function ask(CorpusScope $scope, string $question, array $history = []): Answer
    {
        $question = trim($question);
        if ($question === '' || ! mb_check_encoding($question, 'UTF-8') || mb_strlen($question) > $this->settings->integer('max_question_characters', 1, 20000)) {
            throw new InvalidArgumentException('Question is empty or exceeds the configured limit.');
        }
        if (! array_is_list($history) || count($history) > $this->settings->integer('max_history_messages', 0, 20)) {
            throw new InvalidArgumentException('Conversation history exceeds the configured limit.');
        }
        $historyCharacters = 0;
        $validatedHistory = [];
        foreach ($history as $message) {
            if (! is_array($message) || ! isset($message['role'], $message['content']) || ! in_array($message['role'], ['user', 'assistant'], true) || ! is_string($message['content']) || ! mb_check_encoding($message['content'], 'UTF-8')) {
                throw new InvalidArgumentException('History requires user or assistant text messages.');
            }
            $historyCharacters += mb_strlen($message['content']);
            $validatedHistory[] = ['role' => $message['role'], 'content' => $message['content']];
        }
        if ($historyCharacters > $this->settings->integer('max_history_characters', 0, 40000)) {
            throw new InvalidArgumentException('Conversation history exceeds the configured limit.');
        }
        if (! $this->manuals->hasPublishedCorpus($scope)) {
            return new Answer('no_corpus');
        }
        try {
            $evidence = $this->manuals->search($scope, $question, $this->settings->integer('retrieval_limit', 1, 30));
        } catch (Throwable) {
            return new Answer('provider_unavailable');
        }
        if ($evidence === []) {
            return new Answer('no_evidence');
        }
        if (! $this->settings->enabled('chat_enabled')) {
            return new Answer('provider_unavailable', evidence: $evidence);
        }
        try {
            if ($this->database->connection()->transactionLevel() !== 0) {
                return new Answer('provider_unavailable', evidence: $evidence);
            }
            $response = $this->chat->answer($question, $evidence, $validatedHistory, $this->settings->string('chat_provider'), $this->settings->string('chat_model'), $this->settings->integer('provider_timeout', 1, 120));
            if (! isset($response['answer'], $response['citations']) || ! is_string($response['answer']) || trim($response['answer']) === '' || mb_strlen($response['answer']) > 12000 || ! is_array($response['citations']) || ! array_is_list($response['citations']) || $response['citations'] === []) {
                return new Answer('provider_unavailable', evidence: $evidence);
            }
            $allowed = [];
            foreach ($evidence as $item) {
                $allowed[$item->id] = $item;
            }
            foreach ($response['citations'] as $citation) {
                if (! is_string($citation) || ! isset($allowed[$citation])) {
                    return new Answer('provider_unavailable', evidence: $evidence);
                }
            }
            $citations = array_values(array_unique($response['citations']));

            // Provider prose is plain text. Only validated evidence IDs become host links.
            return new Answer('answer', $response['answer'], array_map(fn (string $id): Evidence => $allowed[$id], $citations));
        } catch (Throwable) {
            return new Answer('provider_unavailable', evidence: $evidence);
        }
    }
}
