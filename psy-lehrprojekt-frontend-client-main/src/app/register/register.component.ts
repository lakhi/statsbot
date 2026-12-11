import { Component, output } from "@angular/core";
import { FormsModule, ReactiveFormsModule, UntypedFormBuilder, Validators } from "@angular/forms";

import { MatButtonModule } from "@angular/material/button";
import { MatCardModule } from "@angular/material/card";
import { MatFormFieldModule } from "@angular/material/form-field";
import { MatInputModule } from "@angular/material/input";
import { DataService } from "../data.service";
import { Student } from "../models/student";
import { Router } from "@angular/router";
import {MatCheckboxModule} from '@angular/material/checkbox';

@Component({
  selector: "app-register",
  templateUrl: "./register.component.html",
  standalone: true,
  imports: [MatInputModule, MatFormFieldModule, MatButtonModule, MatCardModule, FormsModule, ReactiveFormsModule, MatCheckboxModule],
  styleUrls: ["./register.component.css"],
})
export class RegisterComponent {

  registered = output<Student>();

  registrierungForm;

  success = false;
  registrationerror = false;
  errortext = "";
  //true while POST /register is on its way: one request per acceptance
  submitting = false;

  constructor(
    private fb: UntypedFormBuilder,
    private dataService: DataService,
    private router: Router,
  )
  {
    this.registrierungForm = this.fb.group({
      dsgvo_check: [false, Validators.requiredTrue]
    });

   }



  onSubmit() {
    //A second click while the first request is on its way used to send a
    //second POST /register. For a new student both can create a students row
    //before either sees the other, and the study's allocation then has to
    //repair two rows for one uid (Allocator::allocate).
    if (this.submitting) {
      return;
    }
    this.submitting = true;
    this.success = false;
    this.registrationerror = false;

    const student = new Student();

    this.dataService.registerStudent(student).subscribe({
      next: data => {

        this.registered.emit(data);

        this.success = true;
      },
      //DataService has already shown the error; let the student try again
      error: () => {
        this.submitting = false;
      },
    });
  }

}
