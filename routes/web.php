<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Laraplate\AI\Http\Controllers\AgentController;
use Laraplate\AI\Http\Controllers\AssistantWriteController;
use Laraplate\AI\Http\Controllers\CapabilitiesController;
use Laraplate\AI\Http\Controllers\ChatController;
use Laraplate\AI\Http\Controllers\DocumentationSearchController;
use Laraplate\AI\Http\Controllers\ExportDownloadController;
use Laraplate\AI\Http\Controllers\SuggestionController;
use Laraplate\AI\Http\Middleware\EnsureAssistantEnabled;
use Laraplate\AI\Http\Middleware\ResolveAssistantApplicationContext;

Route::get('ai/capabilities', [CapabilitiesController::class, 'show'])->middleware('auth')->name('capabilities');
// Authenticated by the controller, like the message routes: an `auth` redirect to a login page cannot serve a stream client.
Route::post('ai/agent', [AgentController::class, 'run'])->middleware([EnsureAssistantEnabled::class, 'throttle:assistant', ResolveAssistantApplicationContext::class])->name('agent');

// A CRUD export the assistant stored, by the signed temporary link it handed back: the exporting user only.
Route::get('ai/exports/{user}/{file}', [ExportDownloadController::class, 'download'])->middleware(['auth', 'signed'])->name('exports.download');

Route::prefix('crud')->name('crud.')->group(function (): void {
    // Documentation passages for the command palette, GET or POST like Core's search route. `documentation` is a
    // reserved entity name: this route is registered before Core's generic `search/{module}/{entity?}`, whose web
    // routes Core defers until boot ends.
    // It takes every module segment, so a malformed one answers 404 here instead of reaching Core as an entity.
    Route::match(['get', 'post'], 'search/{module}/documentation', [DocumentationSearchController::class, 'search'])
        ->middleware(['auth', 'throttle:documentation-search'])
        ->name('documentation.search');

    // One documentation document, or the section a search found, read from the index under the access rules of
    // the search. Registered before Core's generic `detail/{module}/{entity}`, like the search route, for the same
    // reserved entity name.
    Route::get('detail/{module}/documentation', [DocumentationSearchController::class, 'read'])
        ->middleware(['auth', 'throttle:documentation-read'])
        ->name('documentation.read');

    // Chat routes: every one answers 403 FEATURE_DISABLED while the assistant is off
    Route::controller(ChatController::class)->middleware(EnsureAssistantEnabled::class)->group(function (): void {
        Route::get('select/ai/conversations', 'listConversations')->name('conversations.list');
        Route::post('insert/ai/conversations', 'insertConversation')->name('conversations.insert');
        Route::get('detail/ai/conversations/{conversation}', 'detailConversation')->name('conversations.detail');
        Route::post('update/ai/conversations/{conversation}/memory', 'updateConversationMemory')->name('conversations.memory');
        Route::delete('delete/ai/conversations/{conversation}', 'deleteConversation')->name('conversations.delete');
        Route::get('select/ai/conversations/{conversation}/messages', 'listMessages')->name('messages.list');
        Route::post('stream/ai/conversations/{conversation}/messages', 'streamMessage')->middleware(['throttle:assistant', ResolveAssistantApplicationContext::class])->name('messages.stream');
        Route::post('insert/ai/conversations/{conversation}/messages', 'insertMessage')->middleware(['throttle:assistant', ResolveAssistantApplicationContext::class])->name('messages.insert');
    });

    // The person decides on what the assistant proposed: outside the model, as the authenticated user
    Route::controller(AssistantWriteController::class)->middleware(EnsureAssistantEnabled::class)->group(function (): void {
        Route::get('detail/ai/assistant-writes/{proposal}', 'show')->name('assistant-writes.show');
        Route::post('update/ai/assistant-writes/{proposal}/confirm', 'confirm')->name('assistant-writes.confirm');
        Route::post('update/ai/assistant-writes/{proposal}/reject', 'reject')->name('assistant-writes.reject');
    });

    // Contextual suggestions routes
    Route::controller(SuggestionController::class)->group(function (): void {
        Route::get('select/ai/suggestions', 'listSuggestions')->name('suggestions.list');
        Route::post('insert/ai/suggestions', 'generateSuggestion')->middleware('throttle:assistant')->name('suggestions.generate');
        Route::post('update/ai/suggestions/{suggestion}/dismiss', 'dismissSuggestion')->name('suggestions.dismiss');
    });
});
