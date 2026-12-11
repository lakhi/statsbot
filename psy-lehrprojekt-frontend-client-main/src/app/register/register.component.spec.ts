import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';

import { RegisterComponent } from './register.component';
import { Student } from '../models/student';

describe('RegisterComponent', () => {
  let httpMock: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      imports: [RegisterComponent],
      providers: [provideHttpClient(), provideHttpClientTesting(), provideNoopAnimations()]
    });
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => httpMock.verify());

  function accepted() {
    const fixture = TestBed.createComponent(RegisterComponent);
    fixture.componentInstance.registrierungForm.setValue({ dsgvo_check: true });
    fixture.detectChanges();
    return fixture;
  }

  function button(fixture: { nativeElement: HTMLElement }): HTMLButtonElement {
    return fixture.nativeElement.querySelector('button[type="submit"]') as HTMLButtonElement;
  }

  // A second POST /register for a NEW student can create a second students
  // row for the same uid, which the backend then has to repair.
  it('sends one request however often the disclaimer is submitted', () => {
    const fixture = accepted();
    const emitted: Student[] = [];
    fixture.componentInstance.registered.subscribe(s => emitted.push(s));

    fixture.componentInstance.onSubmit();
    fixture.componentInstance.onSubmit();
    fixture.detectChanges();
    expect(button(fixture).disabled).toBeTrue();

    const req = httpMock.expectOne(r => r.url.endsWith('register'));
    req.flush({ uid: 'u1', firstname: 'A', lastname: 'B', token_left: 1, token_limit: 1, registered: true, activated: true });
    expect(emitted.length).toBe(1);
  });

  it('lets the student try again after a failed request', () => {
    const fixture = accepted();

    fixture.componentInstance.onSubmit();
    httpMock.expectOne(r => r.url.endsWith('register')).flush('boom', { status: 500, statusText: 'Server Error' });
    fixture.detectChanges();
    expect(button(fixture).disabled).toBeFalse();

    fixture.componentInstance.onSubmit();
    httpMock.expectOne(r => r.url.endsWith('register')).flush({});
  });
});
