import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Injectable } from '@angular/core';
import { environment } from '../environments/environment';
import { catchError, Observable, of, throwError } from 'rxjs';
import { Message } from './models/message';
import { Answer } from './models/answer';
import { Student } from './models/student';
import { History } from './models/history';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TestArm, testArmFromPath } from './test-arm';

//What the student is told when sending a message fails, for the statuses that
//have a better answer than "reload". Anything else gets the generic notice.
//  409  the study opened while this tab was in the chat and the student has no
//       condition yet: ChatComponent hands over to the disclaimer, so say what
//       that screen wants
//  502  the model failed or blanked the answer   } the backend logs both as a
//  504  the model did not answer in time         } turn_error; ChatComponent
//       has already put the text back, so sending again is all it takes
const TURN_ERRORS: Record<number, string> = {
  409: 'Please agree to the conditions of use to continue.',
  502: 'StatsBot could not answer this time. Please send your message again.',
  504: 'StatsBot could not answer this time. Please send your message again.',
};

@Injectable({
  providedIn: 'root',
})
export class DataService {

  url = environment.url;

  //arm pinned by an internal test URL; null everywhere else, always on the live build
  testArm: TestArm | null = testArmFromPath(window.location.pathname);

  constructor(private http: HttpClient, private snackBar: MatSnackBar) {



   }

    getStudent(): Observable<Student>{

      return this.http.get<Student>(this.url+"student").pipe(
        catchError(this.handleError)
      );

    }

    registerStudent(student: Partial<Student>){

      return this.http.post<Student>(this.url+"register", {"register": student}).pipe(
        catchError(this.handleError)
      );

    }

    sendMessages(messages: Message[], started: number): Observable<Answer>{

      //drop the locally-generated tutor greeting: it is UI copy, never part of
      //the dialogue the backend stores or sends on to the model
      let messagesToSend = [...messages];
      messagesToSend.shift();

      //only role + content go to the backend; `sources` on assistant turns is
      //display state and would fail the route's validation
      const payload = messagesToSend.map(m => ({role: m.role, content: m.content}));

      const body: {messages: typeof payload, started: number, test_arm?: string} = {"messages": payload, "started": started};
      if(this.testArm){
        body.test_arm = this.testArm.arm;
      }

      return this.http.post<Answer>(this.url+"messages", body).pipe(
        catchError(this.handleTurnError)
      );

    }

    getHistory(): Observable<History[]>{

      return this.http.get<History[]>(this.url+"history").pipe(
        catchError(this.handleError)
      );;

    }


    loadThread(started: number): Observable<History[]>{

      return this.http.get<History[]>(this.url+"history/"+started).pipe(
        catchError(this.handleError)
      );;

    }



    private handleError = (error: HttpErrorResponse) =>  {

      this.snackBar.open('Something went wrong. Please reload StatsBot in browser and try again!', '', {
        duration: 5000
      });

      //rethrow the original response, not a generic Error: callers need the
      //status (ChatComponent re-reads the budget on a 403)
      return throwError(() => error);
    }

    //sendMessages only: the statuses in TURN_ERRORS get their own wording
    private handleTurnError = (error: HttpErrorResponse) =>  {

      const text = TURN_ERRORS[error.status];
      if(!text){
        return this.handleError(error);
      }

      this.snackBar.open(text, '', {
        duration: 5000
      });

      return throwError(() => error);
    }


}
