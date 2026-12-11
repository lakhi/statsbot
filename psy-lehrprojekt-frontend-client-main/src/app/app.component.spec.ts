import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { By } from '@angular/platform-browser';

import { AppComponent } from './app.component';
import { ChatComponent } from './chat/chat.component';
import { Student } from './models/student';

function student(registered: boolean): Student {
  return { uid: 'u1', firstname: 'Ada', lastname: 'L', token_left: 50000, token_limit: 50000, registered, activated: true };
}

describe('AppComponent', () => {
  let httpMock: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      imports: [AppComponent],
      providers: [provideHttpClient(), provideHttpClientTesting(), provideNoopAnimations()]
    });
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => httpMock.verify());

  function screen(fixture: { nativeElement: HTMLElement }): string {
    if (fixture.nativeElement.querySelector('app-register')) { return 'disclaimer'; }
    if (fixture.nativeElement.querySelector('app-chat')) { return 'chat'; }
    return 'none';
  }

  it('shows the disclaimer to a student who has not accepted it', () => {
    const fixture = TestBed.createComponent(AppComponent);
    httpMock.expectOne(r => r.url.endsWith('student')).flush(student(false));
    fixture.detectChanges();
    expect(screen(fixture)).toBe('disclaimer');
  });

  // A tab left open across the study's opening instant: the backend refuses
  // the next turn with 409 and /student now reports registered=false.
  it('swaps the chat for the disclaimer when a turn is refused with 409', () => {
    const fixture = TestBed.createComponent(AppComponent);
    httpMock.expectOne(r => r.url.endsWith('student')).flush(student(true));
    fixture.detectChanges();
    expect(screen(fixture)).toBe('chat');

    const chat = fixture.debugElement.query(By.directive(ChatComponent)).componentInstance as ChatComponent;
    chat.allocationRequired.emit();

    httpMock.expectOne(r => r.url.endsWith('student')).flush(student(false));
    fixture.detectChanges();
    expect(screen(fixture)).toBe('disclaimer');
  });
});
