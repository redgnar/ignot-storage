<?php

declare(strict_types=1);

namespace Brokerage\Store;

enum ObjectType: string
{
    case Broker = 'broker';
    case Employee = 'employee';
    case Insurer = 'insurer';
    case InsuranceLine = 'insurance_line';
    case Customer = 'customer';
    case CustomerAddress = 'customer_address';
    case Contract = 'contract';
    case MotorRisk = 'motor_risk';
    case HomeRisk = 'home_risk';
    case Claim = 'claim';
}
