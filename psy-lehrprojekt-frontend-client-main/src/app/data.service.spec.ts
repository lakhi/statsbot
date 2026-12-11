import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse, provideHttpClient } from '@angular/common/http';
import { MatSnackBar } from '@angular/material/snack-bar';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';

import { DataService } from './data.service';
import { Message } from './models/message';

describe('DataService', () => {
  let service: DataService;
  let httpMock: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), provideNoopAnimations()]
    });
    service = TestBed.inject(DataService);
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => httpMock.verify());

  function dialogue(): Message[] {
    const greeting = Object.assign(new Message(), { role: 'assistant', content: 'Hello' });
    const question = Object.assign(new Message(), { role: 'user', content: 'What is a p-value?' });
    return [greeting, question];
  }

  it('should be created', () => {
    expect(service).toBeTruthy();
  });

  it('pins no arm outside a test URL', () => {
    // Karma serves from /context.html, like a student on the live site
    expect(service.testArm).toBeNull();

    service.sendMessages(dialogue(), 1).subscribe();
    const req = httpMock.expectOne(r => r.url.endsWith('messages'));
    expect('test_arm' in req.request.body).toBeFalse();
    req.flush({ content: 'a', token_left: 1 });
  });

  it('sends the pinned arm with every message on a test URL', () => {
    service.testArm = { arm: 'rag_salient', label: 'Salient RAG' };

    service.sendMessages(dialogue(), 1).subscribe();
    const req = httpMock.expectOne(r => r.url.endsWith('messages'));
    expect(req.request.body.test_arm).toBe('rag_salient');
    // the greeting is UI copy and never leaves the browser
    expect(req.request.body.messages).toEqual([{ role: 'user', content: 'What is a p-value?' }]);
    req.flush({ content: 'a', token_left: 1, sources: [] });
  });

  describe('what a failed message tells the student', () => {
    let notices: string[];

    beforeEach(() => {
      notices = [];
      spyOn(TestBed.inject(MatSnackBar), 'open').and.callFake((text: string) => {
        notices.push(text);
        return null as never;
      });
    });

    function failTurn(status: number): HttpErrorResponse | undefined {
      let caught: HttpErrorResponse | undefined;
      service.sendMessages(dialogue(), 1).subscribe({ error: e => caught = e });
      httpMock.expectOne(r => r.url.endsWith('messages'))
        .flush({ message: 'x' }, { status, statusText: 'x' });
      return caught;
    }

    it('a model failure or timeout asks for a resend, not a reload', () => {
      for (const status of [502, 504]) {
        const err = failTurn(status);
        expect(err?.status).toBe(status); // the caller still gets the real response
      }
      expect(notices).toEqual([
        'StatsBot could not answer this time. Please send your message again.',
        'StatsBot could not answer this time. Please send your message again.',
      ]);
    });

    it('a 409 points to the conditions the next screen asks for', () => {
      expect(failTurn(409)?.status).toBe(409);
      expect(notices).toEqual(['Please agree to the conditions of use to continue.']);
    });

    it('anything else keeps the generic notice', () => {
      failTurn(500);
      failTurn(403);
      expect(notices.length).toBe(2);
      expect(notices.every(n => n.startsWith('Something went wrong'))).toBeTrue();
    });

    it('other requests keep the generic notice even on a 502', () => {
      service.getHistory().subscribe({ error: () => undefined });
      httpMock.expectOne(r => r.url.endsWith('history'))
        .flush('bad gateway', { status: 502, statusText: 'Bad Gateway' });
      expect(notices.length).toBe(1);
      expect(notices[0]).toContain('Something went wrong');
    });
  });
});
