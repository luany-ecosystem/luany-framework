<?php

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Routing\Route;
use Luany\Database\QueryBuilder;

$notes = fn (): QueryBuilder => (new QueryBuilder(app('connection')))->table('notes');

Route::get('/notes', fn () => view('notes', ['notes' => $notes()->get()]));
Route::post('/notes', function (Request $request) use ($notes) {
    $data = validate($request->body(), ['title' => ['required', 'string', 'max:20']], '/notes');
    $notes()->insert($data);
    flash('success', 'Saved.');

    return redirect('/notes');
});
Route::get('/api/notes/{id}', fn (Request $request, int $id) => Response::json(['data' => $notes()->where('id', $id)->first(), 'q' => $request->query('q')]));
Route::put('/echo', fn (Request $request) => Response::json(['method' => $request->method(), 'body' => $request->body(), 'ip' => $request->ip(), 'x' => $request->header('X-Team'), 'secret' => $request->cookie('seen')]));
Route::get('/cookie', fn () => Response::make('ok')->cookie('seen', 'yes é'));
Route::get('/forget', fn () => Response::make('ok')->forgetCookie('seen'));
Route::get('/broken', function () { throw new DomainException('stock is negative'); });
Route::get('/mail', function () { mailer()->to('ana@example.com')->subject('Hi')->sendText('x'); return 'sent'; });
Route::get('/loop', fn () => redirect('/loop'));
