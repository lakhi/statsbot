import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';

import { ChatComponent } from './chat.component';
import { Student } from '../models/student';

function student(token_left: number, token_limit: number): Student {
  return { uid: 'u1', firstname: 'Ada', lastname: 'L', token_left, token_limit, registered: true, activated: true };
}

describe('ChatComponent', () => {
  let component: ChatComponent;
  let fixture: ComponentFixture<ChatComponent>;
  let httpMock: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [ChatComponent],
      providers: [provideHttpClient(), provideHttpClientTesting(), provideNoopAnimations()]
    })
    .compileComponents();

    fixture = TestBed.createComponent(ChatComponent);
    component = fixture.componentInstance;
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => httpMock.verify());

  function render(left: number, limit: number) {
    fixture.componentRef.setInput('student', student(left, limit));
    fixture.detectChanges();
  }

  function notice(): string | null {
    const el: HTMLElement | null = fixture.nativeElement.querySelector('.budget-notice');
    return el ? el.textContent!.replace(/\s+/g, ' ').trim() : null;
  }

  async function typeMessage(text: string) {
    component.newMessage.set(text);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  function sendButton(): HTMLButtonElement {
    return fixture.nativeElement.querySelector('.send-container button');
  }

  it('should create', () => {
    fixture.detectChanges();
    expect(component).toBeTruthy();
    expect(notice()).toBeNull();
  });

  describe('budget display', () => {

    it('never shows the budget itself', () => {
      render(250000, 500000);
      const text: string = fixture.nativeElement.textContent;
      expect(text).not.toContain('250000');
      expect(text).not.toContain('500000');
      expect(text).not.toMatch(/credits|costs/i);
    });

    it('shows nothing below 90% used', () => {
      render(50001, 500000); // 89.9998% used
      expect(notice()).toBeNull();
    });

    it('flags exactly 90% used', () => {
      render(50000, 500000);
      expect(notice()).toContain('You have used 90% of your StatsBot budget.');
    });

    it('rounds down, so it never reads 100% while tokens are left', () => {
      render(2000, 500000); // 99.6% used
      expect(notice()).toContain('99%');
      expect(component.budgetExhausted()).toBeFalse();
    });

    it('says the budget is used up at 0 and links the contact', () => {
      render(0, 500000);
      expect(notice()).toContain('Your StatsBot budget is used up.');
      expect(notice()).toContain('Akshay Lakhi');
      const link: HTMLAnchorElement = fixture.nativeElement.querySelector('.budget-notice a');
      expect(link.getAttribute('href')).toBe('mailto:akshay.lakhi@univie.ac.at');
      expect(link.textContent).toBe('akshay.lakhi@univie.ac.at');
    });

    it('treats a limit of 0 as used up, not NaN%', () => {
      render(0, 0);
      expect(notice()).toContain('used up');
      expect(fixture.nativeElement.textContent).not.toContain('NaN');
    });

    it('hides the progress bar while idle', () => {
      render(500000, 500000);
      const bar: HTMLElement = fixture.nativeElement.querySelector('mat-progress-bar');
      expect(bar.style.visibility).toBe('hidden');
    });
  });

  describe('sending', () => {

    it('enables Send with budget left, even when the topic already cost more than is left', async () => {
      render(60000, 500000);
      await typeMessage('What is a p-value?');
      expect(sendButton().disabled).toBeFalse();
    });

    it('disables Send, and ignores Enter, once the budget is used up', async () => {
      render(0, 500000);
      await typeMessage('What is a p-value?');
      expect(sendButton().disabled).toBeTrue();

      component.sendMessage();
      httpMock.expectNone(r => r.url.endsWith('messages'));
    });

    it('raises the notice live when an answer crosses 90%', () => {
      render(60000, 500000);
      spyOn(component, 'scrollToEnd');
      expect(notice()).toBeNull();

      component.newMessage.set('What is a p-value?');
      component.sendMessage();
      httpMock.expectOne(r => r.url.endsWith('messages'))
        .flush({ content: 'An answer', token_left: 40000 });
      fixture.detectChanges();

      expect(notice()).toContain('92%');
      expect(component.progressMode()).toBeFalse();
    });

    it('on a failure, stops loading and hands the message back for a retry', () => {
      render(500000, 500000);
      component.newMessage.set('What is a p-value?');
      component.sendMessage();
      expect(component.progressMode()).toBeTrue();

      httpMock.expectOne(r => r.url.endsWith('messages'))
        .flush('boom', { status: 500, statusText: 'Server Error' });

      expect(component.progressMode()).toBeFalse();
      expect(component.messages().map(m => m.role)).toEqual(['assistant']);
      expect(component.newMessage()).toBe('What is a p-value?');
      httpMock.expectNone(r => r.url.endsWith('student'));
    });

    it('on a 403, re-reads the budget so the notice explains why', () => {
      render(30000, 500000); // used up in another tab meanwhile
      component.newMessage.set('What is a p-value?');
      component.sendMessage();

      httpMock.expectOne(r => r.url.endsWith('messages'))
        .flush({ message: 'no tokens left' }, { status: 403, statusText: 'Forbidden' });
      httpMock.expectOne(r => r.url.endsWith('student'))
        .flush(student(-1200, 500000));
      fixture.detectChanges();

      expect(component.progressMode()).toBeFalse();
      expect(notice()).toContain('used up');
    });

    it('on a 409, hands the message back and asks for the disclaimer', () => {
      render(50000, 50000); // tab opened before the study, no condition yet
      let asked = 0;
      component.allocationRequired.subscribe(() => asked++);
      component.newMessage.set('What is a p-value?');
      component.sendMessage();

      httpMock.expectOne(r => r.url.endsWith('messages'))
        .flush({ message: 'allocation required' }, { status: 409, statusText: 'Conflict' });

      expect(asked).toBe(1);
      expect(component.progressMode()).toBeFalse();
      expect(component.messages().map(m => m.role)).toEqual(['assistant']);
      expect(component.newMessage()).toBe('What is a p-value?');
      // the student is re-read by AppComponent, not here
      httpMock.expectNone(r => r.url.endsWith('student'));
    });

    it('on a model failure (502/504), stays in the chat for a resend', () => {
      render(500000, 500000);
      let asked = 0;
      component.allocationRequired.subscribe(() => asked++);

      for (const status of [502, 504]) {
        component.newMessage.set('What is a p-value?');
        component.sendMessage();
        httpMock.expectOne(r => r.url.endsWith('messages'))
          .flush({ message: 'x' }, { status, statusText: 'x' });
        expect(component.newMessage()).toBe('What is a p-value?');
      }

      expect(asked).toBe(0);
      expect(component.messages().map(m => m.role)).toEqual(['assistant']);
      httpMock.expectNone(r => r.url.endsWith('student'));
    });

    it('sends on Enter without leaking the newline into the next message', async () => {
      render(500000, 500000);
      spyOn(component, 'scrollToEnd');
      await typeMessage('What is a p-value?');

      const enter = new KeyboardEvent('keydown', { key: 'Enter', cancelable: true });
      fixture.nativeElement.querySelector('textarea').dispatchEvent(enter);

      expect(enter.defaultPrevented).toBeTrue();
      const req = httpMock.expectOne(r => r.url.endsWith('messages'));
      expect(req.request.body.messages.at(-1).content).toBe('What is a p-value?');
      req.flush({ content: 'An answer', token_left: 490000 });
    });

    it('leaves Shift+Enter alone, so students can still break a line', async () => {
      render(500000, 500000);
      await typeMessage('line one');

      const shiftEnter = new KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, cancelable: true });
      fixture.nativeElement.querySelector('textarea').dispatchEvent(shiftEnter);

      expect(shiftEnter.defaultPrevented).toBeFalse();
      httpMock.expectNone(r => r.url.endsWith('messages'));
    });
  });

  describe('sources (the only difference between the RAG arms)', () => {

    function answer(body: object) {
      render(500000, 500000);
      spyOn(component, 'scrollToEnd');
      component.newMessage.set('When do I use a t-test?');
      component.sendMessage();
      httpMock.expectOne(r => r.url.endsWith('messages')).flush(body);
      fixture.detectChanges();
    }

    function chips(): string[] {
      return Array.from(fixture.nativeElement.querySelectorAll('.source-chip'))
        .map(el => (el as HTMLElement).textContent!.replace('description', '').replace(/\s+/g, ' ').trim());
    }

    function hasNote(): boolean {
      return fixture.nativeElement.querySelector('.sources-none') !== null;
    }

    it('salient: shows a chip per cited source', () => {
      answer({ content: 'Use it to compare two means.', token_left: 1,
        sources: [{ id: 'v14-012', label: 'Vorlesung 14: t-Test I, Folie 12' },
                  { id: 'k23-4', label: 'Klausur 2023, Aufgabe 4' }] });

      expect(chips()).toEqual(['Vorlesung 14: t-Test I, Folie 12', 'Klausur 2023, Aufgabe 4']);
      expect(hasNote()).toBeFalse();
    });

    it('salient: the access note is hover text, and a grey line only on touch screens', () => {
      const note = 'The materials are accessible to enrolled students of the course';
      answer({ content: 'x', token_left: 1, sources: [{ id: 'a', label: 'Vorlesung 14: t-Test I, Folie 12' }] });

      expect((fixture.nativeElement.querySelector('.source-chip') as HTMLElement).title).toBe(note);
      const line = fixture.nativeElement.querySelector('.sources-access') as HTMLElement;
      expect(line.textContent!.trim()).toBe(note);
      // shown exactly where hover is missing, whatever this test browser is
      expect(getComputedStyle(line).display).toBe(matchMedia('(hover: none)').matches ? 'block' : 'none');
    });

    it('salient: says so when the answer cites no course material', () => {
      answer({ content: 'Use it to compare two means.', token_left: 1, sources: [] });

      expect(chips()).toEqual([]);
      expect(hasNote()).toBeTrue();
      expect(fixture.nativeElement.querySelector('.sources-none').textContent)
        .toContain('No matching course material found');
    });

    it('no-RAG and non-salient: no chip, no note, nothing that hints at a source', () => {
      answer({ content: 'Use it to compare two means.', token_left: 1 });

      expect(chips()).toEqual([]);
      expect(hasNote()).toBeFalse();
      expect(fixture.nativeElement.textContent).not.toMatch(/source|course material|Quelle/i);
    });

    it('salient: stacks the chips and lets only the topic shorten', () => {
      const label = 'Statistik für Fortgeschrittene · Einheit 5: Logistische Regressionsanalyse · Folie 25';
      answer({ content: 'Use it for binary outcomes.', token_left: 1,
        sources: [{ id: 'sfg-e5-025', label,
          cite: { course: 'Statistik für Fortgeschrittene', doc: 'Einheit 5',
                  topic: 'Logistische Regressionsanalyse', pos: 'Folie 25' } },
                  { id: 'k23-5', label: 'Statistik I · Prüfung SoSe 2023, 1. Termin · Frage 5',
          cite: { course: 'Statistik I', doc: 'Prüfung SoSe 2023, 1. Termin', topic: null, pos: 'Frage 5' } }] });

      // screen readers get the full label (the DOM puts the topic last); hover says who can open the materials
      const all = Array.from(fixture.nativeElement.querySelectorAll('.source-chip')) as HTMLElement[];
      expect(all.map(c => c.getAttribute('aria-label'))).toEqual([label, 'Statistik I · Prüfung SoSe 2023, 1. Termin · Frage 5']);
      expect(all.map(c => c.title)).toEqual(Array(2).fill('The materials are accessible to enrolled students of the course'));

      const chip = all[0];
      expect(chip.querySelector('.cite-where')!.textContent).toContain('Statistik für Fortgeschrittene · Einheit 5');
      expect(chip.querySelector('.cite-topic')!.textContent).toContain('Logistische Regressionsanalyse');
      expect(chip.querySelector('.cite-pos')!.textContent).toContain('Folie 25');
      // an exam chip has no topic part at all
      expect(fixture.nativeElement.querySelectorAll('.source-chip')[1].querySelector('.cite-topic')).toBeNull();

      const styles = (sel: string) => getComputedStyle(fixture.nativeElement.querySelector(sel));
      expect(styles('.sources').flexDirection).toBe('column');
      expect(styles('.cite-topic').textOverflow).toBe('ellipsis');
      expect(styles('.cite-pos').whiteSpace).toBe('nowrap');
    });

    it('salient: a tap shows the full label in place, without the chip looking clickable', () => {
      answer({ content: 'x', token_left: 1, sources: [{ id: 'a', label: 'Statistik I · Vorlesung 14: t-Test · Folie 11',
        cite: { course: 'Statistik I', doc: 'Vorlesung 14', topic: 't-Test', pos: 'Folie 11' } }] });
      const chip = fixture.nativeElement.querySelector('.source-chip') as HTMLElement;
      expect(getComputedStyle(chip).cursor).toBe('default');

      chip.click();
      expect(chip.classList).toContain('expanded');
      expect(getComputedStyle(chip).whiteSpace).toBe('normal');

      chip.click();
      expect(chip.classList).not.toContain('expanded');
    });

    it('shows students no test tag', () => {
      render(500000, 500000);
      expect(fixture.nativeElement.querySelector('.test-arm-tag')).toBeNull();
    });
  });

  describe('loading an old thread', () => {

    it('replays the sources each answer showed live', () => {
      render(500000, 500000);
      component.loadThread(1700000000000);

      httpMock.expectOne(r => r.url.endsWith('history/1700000000000')).flush([
        { id: 1, sent: 'q1', received: 'a1', started: 1700000000000, created_at: '2026-11-25' },
        { id: 2, sent: 'q2', received: 'a2', started: 1700000000000, created_at: '2026-11-25',
          sources: [{ id: 'v14-012', label: 'Vorlesung 14: t-Test I, Folie 12' }] },
        { id: 3, sent: 'q3', received: 'a3', started: 1700000000000, created_at: '2026-11-25', sources: [] },
      ]);
      fixture.detectChanges();

      const answers = component.messages().filter(m => m.role === 'assistant').slice(1);
      expect(answers.map(m => m.sources)).toEqual([
        undefined,
        [{ id: 'v14-012', label: 'Vorlesung 14: t-Test I, Folie 12' }],
        [],
      ]);
      expect(fixture.nativeElement.querySelectorAll('.source-chip').length).toBe(1);
      expect(fixture.nativeElement.querySelectorAll('.sources-none').length).toBe(1);
    });

    it('stops loading when the request fails', () => {
      render(500000, 500000);
      component.loadThread(1700000000000);
      expect(component.progressMode()).toBeTrue();

      httpMock.expectOne(r => r.url.endsWith('history/1700000000000'))
        .flush('boom', { status: 500, statusText: 'Server Error' });

      expect(component.progressMode()).toBeFalse();
      expect(component.messages().length).toBe(1); // the greeting, untouched
    });
  });
});
