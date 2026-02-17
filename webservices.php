<?php


namespace AppBundle\Controller;

use AppBundle\Entity\ApiUser;
use AppBundle\Entity\User;
use FOS\RestBundle\Controller\Annotations\RouteResource;
use FOS\RestBundle\Controller\FOSRestController;
use SimpleXMLElement;
use SoapClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;


/**
 * Class HomeController
 * @package AppBundle\Rest
 *
 * @RouteResource("/", pluralize=false)
 */
class IktissabController extends FOSRestController
{

    private $allowed_countries = ["SA", "EG"];
    private $allowed_laguages = ["EN", "AR"];
    const STATUS_ERROR = 0;
    const STATUS_OK = 1;
    const SSN_SA_PATTERN = "/^[0-9]{10}$/";
    const SSN_EG_PATTERN = "/^[0-9]{14}$/";
    // const IKTCARD_SA_PATTERN = "/^9[0-9]{7}$/";
    // const IKTCARD_EG_PATTERN = "/^5[0-9]{7}$/";
    const IKTCARD_SA_PATTERN = "/^[0-9]{8}$/";
    const IKTCARD_EG_PATTERN = "/^[0-9]{8}$/";
    const SOAP_URL = "http://www.mobilywebservices.com/SMSWebService/SMSIntegration.asmx?wsdl";


    /**
     * @var Response
     */
    private $unAuthorizedResponse;

    /**
     * @return bool|Response
     */
    private function isRoleUser()
    {
        $roles = $this->get('security.token_storage')->getToken()->getUser()->getRoles();
        if (in_array('ROLE_API_CUSTOMER', $roles)) return true;
        $this->unAuthorizedResponse = $this->handleView($this->view(['success' => false, 'message' => 'Access Denied'], Response::HTTP_FORBIDDEN));
        return false;
    }


    private function getTablePrefix(Request $request)
    {
        $country_id = strtoupper($request->headers->get('country_id'));
        if (in_array($country_id, $this->allowed_countries)) {
            if ($country_id == "EG") {
                return "_" . $country_id;
            }
            return "";
        }
        throw  new NotFoundHttpException();
    }

    private function getLanguage(Request $request)
    {
        return strtoupper($request->getLocale());
    }


    /**
     * @param  Request $request
     * @param  $id
     * @return Response
     */
    public function getIs_ssn_usedAction(Request $request, $id)
    {
        try {
            $iqama_ssn_id = $id;
            $country_id = $this->countryPrefix($request);
            $country_table_suffix = $this->tablePrefix($request);
            $data_validation = $this->validateSSN($iqama_ssn_id, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }

            $conn = $this->getConnEntityManager();
            $stm = $conn->prepare('SELECT ID_no FROM cust_live' . $country_table_suffix . '  WHERE ID_no = ? ');
            $stm->bindValue(1, $iqama_ssn_id);
            $stm->execute();
            $result = $stm->fetch();
            // print_r($result);
            // user data is present in cust_live then do not need to check in cust_stagging_live view
            // and return true response.
            // else if not present then we have to check in the cust_stagging_live view as if this
            // iqama id / ssn is already used in the customer service registration process.
            // $connection = $em->getConnection();
            if ($result['ID_no'] == $iqama_ssn_id) {
                return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Iqama Id/SSN is already registered'.strtolower($country_id)), 'status' => self::STATUS_OK), 200));
            } else {
                // CHECKING STAGING IF IQAMA IS ATTACHED OR NOT
                // $stm = $conn->prepare('SELECT ID_no  FROM cust_staging_live' . $country_table_suffix . ' WHERE  ID_no = ? ');
                // $stm->bindValue(1, $iqama_ssn_id);
                // $stm->execute();
                // $result = $stm->fetchAll();
                // if ($result) {
                // return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Iqama Id/SSN is already registered'.strtolower($country_id)), 'status' => self::STATUS_OK), 200));
                // } else {

                $stm = $conn->prepare('SELECT ID_no  FROM cust_registration' . $country_table_suffix . ' WHERE  ID_no = ? and process != ?  ');
                $stm->bindValue(1, $iqama_ssn_id);
                $stm->bindValue(2, 3);
                $stm->execute();
                $result = $stm->fetchAll();
                if ($result) {
                    return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Iqama Id/SSN is already registered'.strtolower($country_id)), 'status' => self::STATUS_OK), 200));
                } else {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Iqama Id/SSN is not registered'.strtolower($country_id)), 'status' => self::STATUS_OK), 200));
                }
            }
            // }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occured'), 'status' => self::STATUS_ERROR), 200));
        }
    }


    /**
     * @param Request $request
     * @param $ikt_id
     * @return Response
     */
    public function getIs_in_staggingAction(Request $request, $ikt_id)
    {
        try {
            $country_id = $this->countryPrefix($request);
            $country_table_suffix = $this->tablePrefix($request);
            $iktissab_id = $ikt_id;
            $data_validation = $this->validateCard($iktissab_id, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }
            $conn = $this->getConnEntityManager();

            // cust_staging_live is remove
            // as there is no need to check in cust_staging_live
            // we can check from the process flag either
            // 0 , 1 inprocess
            // 2 approved
            // 3 rejected from the cust_registration

            $stm = $conn->prepare('SELECT C_id  FROM cust_registration' . $country_table_suffix . '  WHERE C_id = ? and process !=? ');
            $stm->bindValue(1, $iktissab_id);
            // Process 3 shows that the same card with process 3 ( rejected ) can be updated after rejecting by iktissab
            $stm->bindValue(2, '3');
            $stm->execute();
            $result = $stm->fetch();
            $result['C_id'];
            if ($result['C_id'] == $iktissab_id) {
                return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Iktissab card is pending for registration'), 'status' => self::STATUS_OK), 200));
            }
            else
            {
                // false means the card is not present in cust_registration
                // false will also come as if status is 3 of the same card
                // as this is rejected and will be availalbe to process
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Iktissab card is not present'), 'status' => self::STATUS_OK), 200));
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occured'), 'status' => self::STATUS_ERROR), 200));
        }
    }

    /**
     * @param Request $request
     * @param $ikt_id
     * @return Response
     */

    public function getIs_card_registeredAction(Request $request, $ikt_id)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        try {
            $country_id = $this->countryPrefix($request);
            $dataJson = $request->getContent();
            $data = json_decode($dataJson, true);
            $users_data = $data;
            $iktissab_id = $ikt_id;

            if ($country_id == 'EG') {
                $black_listed_suffix = '_egypt';
                $country_table_suffix = '_EG';
            } else {
                $black_listed_suffix = '';
                $country_table_suffix = '';
            }
            $data_validation = $this->validateCard($iktissab_id, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }

            $conn = $this->getConnEntityManager();
            $stm = $conn->prepare('SELECT C_id  FROM cust_live' . $country_table_suffix . ' WHERE  C_id = ? AND cust_status != ? ');
            $stm->bindValue(1, $iktissab_id);
            $stm->bindValue(2, 'N');
            $stm->execute();
            $result = $stm->fetchAll();
            if ($result) {
                return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Iktissab card is already registered'), 'status' => self::STATUS_OK), 200));
            } else {
                // commented this code by salem suggestion start
                //  $stm = $conn->prepare('SELECT C_id  FROM cust_staging_live' . $country_table_suffix . ' WHERE  C_id = ?   ');
                //  $stm->bindValue(1, $iktissab_id);
                //  $stm->execute();
                //  $result = $stm->fetchAll();
                //  if ($result) {
                //    return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Iktissab card is already registered'), 'status' => self::STATUS_OK), 200));
                //  }  else { end commented code

                // here we are checking as if the card is rejected by iktissab team means process
                // is 3 then we have to allow user to add the card again.
                //

                $stm = $conn->prepare('SELECT *  FROM cust_registration' . $country_table_suffix . ' WHERE  C_id = ?');
                $stm->bindValue(1, $iktissab_id);
                $stm->execute();
                $result = $stm->fetch();
                if ($result) {
                    if ($result['process'] == 0) {
                        return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Iktissab card is already pending for registration'), 'status' => self::STATUS_OK), 200));
                    } elseif ($result['process'] == 1) {
                        return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Iktissab card is already pending for registration'), 'status' => self::STATUS_OK), 200));
                    } elseif ($result['process'] == 2) {
                        return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Iktissab card is already pending for registration'), 'status' => self::STATUS_OK), 200));
                    }elseif ($result['process'] == 3) {
                        // this means we can register the given card number agian as it is rejected and means user can again update it
                        // user can process the card
                        return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('This card is not registerd before'), 'status' => self::STATUS_OK), 200));
                    } else {
                        // user can process the card
                        //
                        return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('This card is not registerd before'), 'status' => self::STATUS_OK), 200));
                    }
                } else {
                    try {
                        $stm = $conn->prepare("SET NOCOUNT ON EXEC cust_black_listed" . $black_listed_suffix . " @cid = :cid");
                        $stm->bindValue("cid", $iktissab_id);
                        $stm->execute();
                        $result = $stm->fetch();
                        $result['C_id'];
                        if ($result['C_id'] == $iktissab_id) {
                            // true not to process the record
                            return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Iktissab card is already registered.Please contact customer support'), 'status' => self::STATUS_OK), 200));
                        } else {
                            // false means user can update this card
                            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('This card is not registerd before'), 'status' => self::STATUS_OK), 200));
                        }
                    } catch (\Exception $e) {
                        // true means not to process the record
                        // also status is invalid
                        return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
                    }
                }
                // } commented code
            }
        } catch (\Exception $e) {
            // true means not to process the record
            // also status is invalid
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }

    /**
     * @param Request $request
     * @param $ikt_id
     * @return Response
     */

    public function getCard_statusAction(Request $request, $ikt_id)
    {
        // before using this method we will use the staging method
        // to chech whether the card is in stagging or not
        // this method is only for the checking the status of the
        // customer in the cust live talble as the card is already registered.
        /*if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }*/
        try {
            $country_id = $this->countryPrefix($request);
            $country_table_suffix = $this->tablePrefix($request);
            $iktissab_id = $ikt_id;

            //$country_id  =  'SA';
            $data_validation = $this->validateCard($iktissab_id, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }
            $conn = $this->getConnEntityManager();
            /****************/
            $stm = $conn->prepare("SELECT C_id , card_status , cust_status FROM cust_live" . $country_table_suffix . " WHERE  C_id = ? ");
            $stm->bindValue(1, $iktissab_id);
            $stm->execute();
            $result = $stm->fetchAll();
            if ($result) {
                $cust_status = trim($result[0]['cust_status']);
                $card_status = trim($result[0]['card_status']);
                if ($cust_status == 'N') {
                    $cust_status = "NEW";
                }
                if ($cust_status == 'A') {
                    $cust_status = "Active";
                }
                if ($cust_status == 'I') {
                    $cust_status = "In-Active";
                }
                if ($card_status == 'U') {
                    $card_status = "Unfreez";
                }
                if ($card_status == 'F') {
                    $card_status = "freez";
                }
                $result = array('C_id' => $result[0]['C_id'], 'card_status' => $card_status, 'cust_status' => $cust_status);
                return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Iktissab id is present'), 'data' => $result, 'status' => self::STATUS_OK), 200));
            } else {
                /***************/
                $stm = $conn->prepare('SELECT C_id  FROM v_cust_black_listed_ksa  WHERE C_id = ? ');
                $stm->bindValue(1, $iktissab_id);
                $stm->execute();
                $result = $stm->fetch();
                $result['C_id'];
                if ($result['C_id'] == $iktissab_id) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Please contact customer support'), 'status' => self::STATUS_OK), 200));
                } else {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Iktissab card not found'), 'status' => self::STATUS_OK), 200));
                }
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false,
                'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }


    /**
     * @param Request $request
     * @return Response
     */

    public function get_citiesAction(Request $request)
    {

        try {
            // $request = Request::createFromGlobals();
            $country_id = $this->countryPrefix($request);
            $country_table_suffix = $this->tablePrefix($request);
            $language = $this->getLocalParam($request);
            // strtoupper($request->getLocale());
            if ($language == "AR") {
                $cityname = "aname";
            } else {
                $cityname = "ename";
            }
            $conn = $this->getConnEntityManager(); // $em->getConnection();
            $stm = $conn->prepare('SELECT city_no , ' . $cityname . ' FROM city_live' . $country_table_suffix);
            $stm->execute();
            $result = $stm->fetchAll();
            if ($result) {
                $data_result = $result;
                return $this->handleView($this->view(array('success' => true,
                    'message' => $this->get('translator')->trans('Record found'), 'data' => $data_result, 'status' => self::STATUS_OK), 200));
            } else {
                $data_result = ''; // modified by --
                return $this->handleView($this->view(array('success' => false,
                    'message' => $this->get('translator')->trans('No record found'), 'data' => $data_result, 'status' => self::STATUS_OK), 200));
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false,
                'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }

    /**
     * @param Request $request
     * @param $city_id
     * @return Response
     */
    public function getAreaAction(Request $request, $city_id)
    {
        try {
            // --> $em = $this->getDoctrine()->getManager("default2");
            // --> $request = Request::createFromGlobals();
            $country_table_suffix = $this->countryPrefix($request); //strtoupper($request->headers->get('country_id'));
            $language = $this->getLocalParam($request);     //strtoupper($request->getLocale());
            if ($language == "AR") {
                $cityname = "aname";
            } else {
                $cityname = "ename";
            }

            // send { "city_id":"92922296"}
            /*
                $dataJson = $request->getContent();
                $data = json_decode($dataJson, true);
                $city_id = $data['city_id'];
            */
            /************************/
            $city_id = $city_id;
            if (!preg_match('/^[0-9]*$/', $city_id)) {
                return $this->handleView($this->view(array('success' => false,
                    'message' => $this->get('translator')->trans('Please provide valid city id'), 'data' => "", 'status' => self::STATUS_ERROR), 200));
            }

            $conn = $this->getConnEntityManager();
            $stm = $conn->prepare('SELECT city_no, area_code , ' . $cityname . '  FROM area_live' . $country_table_suffix . ' WHERE city_no = ? ');
            $stm->bindValue(1, $city_id);
            $stm->execute();
            $result = $stm->fetchAll();
            if ($result) {
                return $this->handleView($this->view(array('success' => true,
                    'message' => $this->get('translator')->trans('Record found'), 'data' => $result, 'status' => self::STATUS_OK), 200));
            } else {
                return $this->handleView($this->view(array('success' => false,
                    'message' => $this->get('translator')->trans('No record found'), 'data' => $result, 'status' => self::STATUS_ERROR), 200));
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false,
                'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }


    }


    public function postAdd_new_userAction(Request $request)
    {
        // added to live
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        try {
            /*
            $request = Request::createFromGlobals();
            $city_id     = $request->headers->get('city_id');
            FOR THE USER REGISTRATION PROCESS WE KEEP THE FOLLOWING FLAG FOR DATA PROCESSING
            0 => FOR NEWLY REGISTERED RECORD ,
            1 FOR THE RECORD IS BIENG PROCESSING ( WITH BE MODIFIED BY THE IKTISSAB TEAM ) ,
            2 => FOR RECORD IS SUCCESSFULLY REGISTERED BY THE IKTISSAB TEAM
            3 => FOR THE RECORD IS REJECTED BY THE IKTISSAB TEAM
            4 => FOR THE UPDATE OF THE PERSONAL INFORMATION
                 WHILE UPDATING USER INFORMATION WE WILL MAKE THE PROCESS FLAG TO 4 SO THAT THESE ARE AVAILABLE FOR THE IKTISSAB TEAM TO PROCESS THE RECORDS
                 AND AFTER UPDATING THE RECORD THE PROCESS FLAG IS AGAIN CHANGED TO 2
            */

            $country_id = $this->countryPrefix($request);
            $language = $this->getLocalParam($request); //strtoupper($request->getLocale()); //$request->headers->get('language');
            $country_table_suffix = $this->tablePrefix($request); //strtoupper($request->headers->get('country_id'));


            $language = substr($language, 0, 1);

            // needtodo
            $dataJson = $request->getContent();

            $data = json_decode($dataJson, true);
            //var_dump($data['users'][0]);
            $user_data = $data;
             $user_data['C_id'];

            // $conn = $this->get('database_connection');
            $conn   = $this->getConnEntityManager(); //$em->getConnection();
            $C_id   = $user_data['C_id'];
            $cname  = $user_data['cname'];
            $gender = $user_data['gender'];
            $ID_no  = $user_data['ID_no'];
            $nat_no = $user_data['nat_no'];

            /*
            $birthdateTemp = new \DateTime($user_data['birthdate']);
            $birthdateTemp->format('dmY');
            $birthdate = $birthdateTemp->format('dmY');
            */
            $birthdate = $user_data['birthdate'];
            $job_no = $user_data['job_no'];
            $Marital_status = $user_data['Marital_status'];
            $lang = $language;
            $city_no = $user_data['city_no'];
            $area = $user_data['area'];
            $mobile = $user_data['mobile'];
            // this field is removed
            //$additional_mobile = $user_data['additional_mobile'];
            $email = $user_data['email'];
            $pur_grp = $user_data['pur_grp'];
            // there fileds are removed
            $pincode = $user_data['pincode'];
            $source = $user_data['source'];

            $data_validation = $this->validateCard($C_id, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => $country_id, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }
            $data_validation = $this->validateSSN($ID_no, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }
            if ($email != "") {
                // fon sa we make suffice emty
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return $this->handleView($this->view(array('success' => false,
                        'message' => $this->get('translator')->trans('Please provide valid email address'), 'status' => self::STATUS_ERROR), 200));
                    // Error
                }
            }

            /******************/
            //echo $mobile;

            if ($country_id == 'EG') {
                if (!preg_match('/^[0-9]{14}$/', $mobile)) {
                    return $this->handleView($this->view(array('success' => false,
                        'message' => $this->get('translator')->trans('Please enter valid 14 digits mobile number'), 'status' => self::STATUS_ERROR), 200));
                } else {
                    $mobile = $this->check_mobile_newuser_EG($mobile);
                }
            } else {
                if (!preg_match('/^[0-9]{10}$/', $mobile)) {
                    return $this->handleView($this->view(array('success' => false,
                        'message' => $this->get('translator')->trans('Please enter valid 10 digits mobile number'), 'status' => self::STATUS_ERROR), 200));
                } else {
                    $mobile = $this->check_mobile_newuser($mobile);
                }
            }
            /******************/

            // echo $mobile; CHECKINGIF THE MOBILE NUMBER PROVIDED IS ASSOCIATED WITH ANOTHER IQAMA ID MEANS ANY IQAMA ID
            // IS REGISTERED WITH THIS MOBILE NUMBER OR NOT
            /*
            $statement = $conn->prepare('SELECT mobile FROM cust_live'.$country_table_suffix.' WHERE mobile = ?   ');
            $statement->bindValue(1, $mobile);
            $statement->execute();
            $resultdata = $statement->fetchAll();
            if($resultdata) {
                $success = false;
                $message = $this->get('translator')->trans('Mobile number is already registered with another Iktissab card');
                $data = array('success' => $success,
                    'message' => $message
                );
                $data = $data;
                $view = $this->view($data, 200)
                    ->setTemplate("default/users.html.twig")
                    ->setTemplateVar('data')
                    ->setTemplateData($data);
                return $this->handleView($view);
            }

            $statement = $conn->prepare('SELECT mobile FROM cust_registration'.$country_table_suffix.' WHERE mobile = ?');
            $statement->bindValue(1, $mobile);
            $statement->execute();
            $resultdata = $statement->fetchAll();
            if($resultdata) {
                $success = false;
                $message = $this->get('translator')->trans('Mobile number is already registered with another Iktissab card');
                $data = array('success' => $success,
                    'message' => $message
                );
                $data = $data;
                $view = $this->view($data, 200)
                    ->setTemplate("default/users.html.twig")
                    ->setTemplateVar('data')
                    ->setTemplateData($data);
                return $this->handleView($view);
            }

            $statement = $conn->prepare('SELECT email FROM cust_registration'.$country_table_suffix.' WHERE email = ?   ');
            $statement->bindValue(1, $email);
            $statement->execute();
            $resultdata = $statement->fetchAll();
            if($resultdata) {
                $success = false;
                $message = $this->get('translator')->trans('Email address is already registered with another Iktissab card');
                $data = array('success' => $success,
                    'message' => $message
                );
                $data = $data;
                $view = $this->view($data, 200)
                    ->setTemplate("default/users.html.twig")
                    ->setTemplateVar('data')
                    ->setTemplateData($data);
                return $this->handleView($view);
            }
            */

            /********************/

            $queryBuilder = $conn->createQueryBuilder();
            // we are using the process 0 as this record is not processessed by iktisssab team,
            // 1 as process by iktissab team
            // 2 approved by iktissab team
            // 3 rejected by iktissab team
            try{
                $process = 0;
                $stm = $queryBuilder
                    ->insert('cust_registration' . $country_table_suffix)
                    ->values(
                        array(

                            'C_id' => '?', 'cname' => '?', 'gender' => '?', 'ID_no' => '?',
                            'nat_no' => '?', 'birthdate' => '?', 'job_no' => '?', 'Marital_status' => '?',
                            'lang' => '?', 'city_no' => '?', 'area' => '?', 'mobile' => '?',
                            'email' => '?', 'pur_grp' => '?', 'process' => '?', 'pincode' => '?', 'source' => '?'
                        )
                    )
                    ->setParameter(0, $C_id)
                    ->setParameter(1, $cname)
                    ->setParameter(2, $gender)
                    ->setParameter(3, $ID_no)
                    ->setParameter(4, $nat_no)
                    ->setParameter(5, $birthdate)
                    ->setParameter(6, $job_no)
                    ->setParameter(7, $Marital_status)
                    ->setParameter(8, $lang)
                    ->setParameter(9, $city_no)
                    ->setParameter(10, $area)
                    ->setParameter(11, $mobile)
                    ->setParameter(12, $email)
                    ->setParameter(13, $pur_grp)
                    ->setParameter(14, $process)
                    ->setParameter(15, $pincode)
                    ->setParameter(16, $source);
                $val = $stm->execute();
                if($val == 1)
                {
                    $stm_sp = $conn->prepare("SET NOCOUNT ON EXEC insert_cust_staging".$country_table_suffix." @c_id = :cid ");
                    $stm_sp->bindValue("cid",$C_id );
                    // $sp_inserted = '';
                    $sp_inserted = $stm_sp->execute();
                    // $result_new_user     = $stm_sp->fetchAll();
                    // print_r($result_new_user);exit;
                    // $result_new_user_sp_upd = $result_new_user[0]['result'];
                    if($sp_inserted == true)
                    {
                        $C_id       = $C_id;
                        $Comments   = "Record is added";
                        $Status     = "Insertion Successfull";
                        $logValues  = array( 'C_id'      => $C_id , 'comments'  => $Comments , 'status'    => $Status );
                        $this->createLogs($request, $logValues);
                        $data = array('success' => true, 'message' => $this->get('translator')->trans('Record added successfully'), 'status' => self::STATUS_OK);
                        $view = $this->view($data, 200);
                        return $this->handleView($view);
                    }
                    else
                    {
                        $C_id       = $C_id;
                        $Comments   = "Unable to add record";
                        $Status     = "Insertion Failed";
                        $logValues  = array( 'C_id'      => $C_id , 'comments'  => $Comments , 'status'    => $Status );
                        $this->createLogs($request, $logValues);
                        // Now deleted the record from the cust_registration table.
                        // so that user will able to add the record again latter time
                        $stmt = $conn->prepare("DELETE FROM cust_registration".$country_table_suffix." where C_id = :C_id ");
                        $params = array('C_id' => $C_id);
                        $stmt->execute($params);
                        $data = array('success' => false, 'message' => $this->get('translator')->trans('Unable to process your request.Please try later'), 'status' => self::STATUS_OK);
                        $view = $this->view($data, 200);
                        return $this->handleView($view);
                    }
                }
                else
                {
                    $data = array('success' => false, 'message' => $this->get('translator')->trans('Unable to add new record'), 'status' => self::STATUS_OK);
                    $view = $this->view($data, 200);
                    return $this->handleView($view);
                }


            } catch (\Exception $e) {

                return $this->handleView($this->view(array('success' => false,
                    'message' => $this->get('translator')->trans('Unable to add new record'), 'status' => self::STATUS_ERROR), 200));

            }


        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false,
                'message' => $this->get('translator')->trans('Unable to add new record'), 'status' => self::STATUS_ERROR), 200));

        }
    }


    public function postUpdate_user_ssnAction(Request $request)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        try
        {
            //$request    = Request::createFromGlobals();
            $country_id = $this->countryPrefix($request);
            $country_table_suffix = $this->tablePrefix($request);
            $language = $this->getLocalParam($request);    // strtoupper($request->getLocale());
            $language = substr($language, 0, 1);
            /************************/
            $conn = $this->getConnEntityManager();

            /*$dataJson   = '{ "C_id":"92922296","field":"iqamassn" , "old_value":"2328160418" ,"new_value":"2328160417", "comments":"testing testing tesiting"}';*/

            $dataJson = $request->getContent();
            $input_data = json_decode($dataJson, true);
            // iktissab card id will be provided from website
            $C_id = $input_data['C_id'];
            $field = $input_data['field'];
            //old value for the iqama ssn will also be provided from the website
            $old_value = $input_data['old_value'];
            // new value will be provided by the user
            $new_value = $input_data['new_value'];
            // currernt date time
            $date_time = date('Y-m-d h:i:s');
            $comments = $input_data['comments'];
            $fields_array = array('iqamassn');
            if (!in_array($field, $fields_array)) {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Please enter valid field name'), 'status' => self::STATUS_ERROR), 200));
            }
            $data_validation = $this->validateCard($C_id, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }


            // validation for iqama ssn
            if ($country_id == 'EG') {
                if (!preg_match('/^[0-9]{14}$/', $old_value)) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Iqama Id/SSN must be 14 digits for Egypt'), 'status' => self::STATUS_ERROR), 200));
                }
            } else {
                // fon sa we make suffice emty
                if (!preg_match('/^[0-9]{10}$/', $old_value)) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Iqama Id/SSN must be 10 digits for Saudi Arabia'), 'status' => self::STATUS_ERROR), 200));
                }
            }

            // validation for iqama ssn
            if ($country_id == 'EG') {
                if (!preg_match('/^[0-9]{14}$/', $new_value)) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Iqama Id/SSN must be 14 digits for Egypt'), 'status' => self::STATUS_ERROR), 200));
                }
            } else {
                // fon sa we make suffice emty
                if (!preg_match('/^[0-9]{10}$/', $new_value)) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Iqama Id/SSN must be 10 digits for Saudi Arabia'), 'status' => self::STATUS_ERROR), 200));
                }
            }


            /***********************/
            // here we will check if the new iqama id is attached with any other card or not
            // it must be a new iqama id
            $stm = $conn->prepare('SELECT C_id FROM cust_live' . $country_table_suffix . '  WHERE ID_no = ? ');
            //$stm->bindValue(1, '28807178800161');
            $stm->bindValue(1, $new_value);

            $stm->execute();
            $result = $stm->fetch();
            if ($result) {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('New Iqama Id/SSN is already used against another iktissab card'.strtolower($country_id)), 'status' => self::STATUS_ERROR), 200));
            }
            /************************/
            // here we also will check if the new iqama id is attached with any other card or not ==> cust_registration
            // it must be a new iqama id
            $stm = $conn->prepare('SELECT C_id FROM cust_registration' . $country_table_suffix . '  WHERE ID_no = ?  ');
            $stm->bindValue(1, $new_value);
            $stm->execute();
            $result = $stm->fetch();
            if ($result) {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('New Iqama Id/SSN is already used against another iktissab card'.strtolower($country_id)), 'status' => self::STATUS_ERROR), 200));
            }


            /*************************/
            // here we check if the iktissab card is associated with the old iqama id or not
            // here we are checking only in the cust_live and not in the cust_registration as the iktissab card is active/already registered
            // here now we have commented the code as the iqama id is provided from site.
            /*
            $stm  = $conn->prepare('SELECT C_id FROM cust_live'.$country_table_suffix.'  WHERE ID_no = ?  ');
            $stm->bindValue(1, $old_value);
            $stm->execute();
            $result = $stm->fetch();
            if($result['C_id'] != $C_id )
            {
                $message = $this->get('translator')->trans('Iqama Id/SSN or Iktissab card is not valid.Iktissab card number provided is not assocaited
                with the old iqama id');
                $success = false;
                $data    = array( 'success'   => $success,
                    'message' => $message
                );
                $view    = $this->view($data,200)
                    ->setTemplate("default/users.html.twig")
                    ->setTemplateVar('data')
                    ->setTemplateData($data);
                return $this->handleView($view);


            }*/

            /************************/
            $queryBuilder = $conn->createQueryBuilder();
            // first check if the iktissab card in present in the
            // also check if the current iktissab id any request is pending or in process
            // if it is pending the or in process then we cannot make a new change request here

            // 0 if the request added by user for updating
            $process_init = 0;
            // 1 if the request has been taken by iktissab team and is in process
            $process_start = 1;
            $C_id;

            $stm = $conn->prepare('SELECT C_id,process FROM cust_registration_update' . $country_table_suffix . '  WHERE C_id = ? AND (process = ? OR process = ? )
             AND field IN (\'lostcard\',\'cname\',\'mobile\',\'iqamassn\')
            ');
            $stm->bindValue(1, $C_id);
            $stm->bindValue(2, $process_init);
            $stm->bindValue(3, $process_start);

            $stm->execute();
            $result = $stm->fetch();
            $result['C_id'];
            if ($result['C_id'] != "") {
                if ($result['process'] == 1) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('You have already make a change request and is in process to update. Hence cannot make a new request'), 'status' => self::STATUS_OK), 200));

                } else {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('You have already make a change request.Hence cannot make a new request'), 'status' => self::STATUS_OK), 200));
                }
            } else {
                try {


                    $stm = $conn->prepare('SELECT C_id , process FROM cust_registration_update' . $country_table_suffix . ' 
                     WHERE C_id != ? AND ( process = ? OR process = ? ) AND new_value = ? 
                       AND field IN (\'iqamassn\')
                    ');

                    $stm->bindValue(1, $C_id);
                    $stm->bindValue(2, $process_init);
                    $stm->bindValue(3, $process_start);
                    $stm->bindValue(4, $new_value);
                    $stm->execute();
                    $result_ssn = $stm->fetch();



                    if($result_ssn)
                    {
                        return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('New Iqama Id/SSN is already used against another iktissab card'.strtolower($country_id)), 'status' => self::STATUS_ERROR), 200));
                    }
                    else
                    {
                        // GET MOBILE NUMBER AND IQAMA OF THE USER
                        //
                        $mob_iqama_data = $this->getMobIqamaId($C_id , $country_table_suffix );
                        $mobile_user = trim($mob_iqama_data['mobile']);
                        $iqama_user  = trim($mob_iqama_data['ID_no']);

                        $process = 0;
                        $stm = $queryBuilder
                            ->insert('cust_registration_update' . $country_table_suffix)
                            ->values(
                                array(
                                    'C_id' => '?', 'field' => '?', 'old_value' => '?', 'new_value' => '?',
                                    'date_time' => '?', 'process' => '?', 'comments' => '?', 'mobile' => '?', 'ID_no' => '?',
                                )
                            )
                            ->setParameter(0, $C_id)
                            ->setParameter(1, $field)
                            ->setParameter(2, $old_value)
                            ->setParameter(3, $new_value)
                            ->setParameter(4, $date_time)
                            ->setParameter(5, $process)
                            ->setParameter(6, $comments)
                            ->setParameter(7, $mobile_user)
                            ->setParameter(8, $iqama_user);
                        $upd_ssn = $stm->execute();
                        $last_inserted_ssn_id = $conn->lastInsertId();


                        if ($upd_ssn == true)
                        {
                            $stm_ssn_sp = $conn->prepare("SET NOCOUNT ON EXEC cust_registration_update_sp".$country_table_suffix." @c_id = :cid , @field = :field  ");
                            $stm_ssn_sp->bindValue("cid",$C_id);
                            $stm_ssn_sp->bindValue("field",'iqamassn' );
                            // todo:sohail restore commented line here
                            $stm_ssn_sp_upd = $stm_ssn_sp->execute();
                            $result_ssn = $stm_ssn_sp->fetchAll();
                            $stm_ssn_sp_upd = $result_ssn[0]['result'];




                            if($stm_ssn_sp_upd == 1)
                            {
                                $Comments   = "Record added";
                                $Status     = "Update ssn";
                                $logValues  =  array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                                $this->createLogs($request, $logValues);
                                return $this->handleView( $this->view( array('success' => true, 'message' => $this->get('translator')->trans('Your request has been added for approval'), 'status' => self::STATUS_OK), 200));
                            }
                            else
                            {
                                $C_id       = $C_id;
                                $Comments   = "Unable to add record";
                                $Status     = "Update ssn";
                                $logValues  =  array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                                $this->createLogs($request, $logValues);
                                // Now deleted the record from the cust_registration table.
                                // so that user will able to add the record again latter time after the
                                // iktissab team approval
                                $stmt   = $conn->prepare("DELETE FROM cust_registration_update".$country_table_suffix." where Rowid = :id ");
                                $params = array('id' => $last_inserted_ssn_id);
                                $stmt->execute($params);
                                $data = array('success' => false, 'message' => $this->get('translator')->trans('You have already make a change request and is in process to update. Hence cannot make a new request'), 'status' => self::STATUS_OK);
                                $view = $this->view($data, 200);
                                return $this->handleView($view);
                            }
                        }
                        else{
                            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
                        }

                    }
                } catch (\Exception $e) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
                }
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false,
                'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }


    /**
     * @return \Symfony\Component\HttpFoundation\Response
     *
     */
    public function postUpdate_lost_cardAction(Request $request)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        try {
            //$request      = Request::createFromGlobals();
            // added to live
            $country_id = $this->countryPrefix($request);
            $country_table_suffix = $this->tablePrefix($request);
            //exit;
            /************************/
            $conn = $this->getConnEntityManager();// --> $em->getConnection();
            // here you have to provide valid iqama id and mobile number associated with that iqama id
            // $dataJson = '{ "ID_no":"2328160417", "field":"lostcard", "old_value":"92922296",  "new_value":"96787135",
            // "comments":"testing testing tesiting" , "mobile":"" }';
            /*$dataJson = '{ "ID_no":"28807178800163",
                            "field":"lostcard",
                            "new_value":"50000000",
                            "comments":"testing testing tesiting",
                            "mobile":"00201003534416"
                         }';*/

            $dataJson = $request->getContent();
            $data = json_decode($dataJson, true);
            $input_data = $data;
            $iqamaid = $input_data['ID_no'];
            $mobile = $input_data['mobile'];
            /***  get old iktissab id , mobile number and card status using Iqama id  **/
            $field = $input_data['field'];
            $new_value = $input_data['new_value'];
            $old_value = $input_data['old_value'];
            // currernt date tieme
            $date_time = date('Y-m-d h:i:s');
            $comments = $input_data['comments'];
            // we have to add mobile number in the update lost card.
            $mobile = $input_data['mobile'];
            $fields_array = array('lostcard');
            if (!in_array($field, $fields_array)) {
                return $this->handleView($this->view(array('success' => false,
                    'message' => $this->get('translator')->trans('Please enter valid field name'), 'status' => self::STATUS_ERROR), 200));
            }


            /*
            // dummp data for testing
            $iktissab_id = '92922294';
            $C_id        =  92922294;
            $field       = 'iqamassn';
            $old_value   = '2328160417';
            $new_value   = "new1@gmail.com";
            $date_time   =  "10-10-10";
            $comments    = "testing comments testing comments";
            */
            $data_validation = $this->validateCard($new_value, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }

            $data_validation = $this->validateCard($old_value, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'] . '333', 'status' => self::STATUS_ERROR), 200));
            }


            $data_validation = $this->validateSSN($iqamaid, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }
            $statement = $conn->prepare('SELECT C_id,mobile,card_status,cust_status FROM cust_live' . $country_table_suffix . ' WHERE ID_no = ?   ');
            $statement->bindValue(1, $iqamaid);
            $statement->execute();
            $lostdata = $statement->fetchAll();
            if ($lostdata) {
                $lostold_value = $lostdata[0]['C_id'];
                $lostmobile = trim($lostdata[0]['mobile']);
                $lostcard_status = trim($lostdata[0]['card_status']);
                $lostcust_status = trim($lostdata[0]['cust_status']);
                $customer_status = array("A", "I");
                // checking if the old card is valid nor not
                if (!in_array($lostcust_status, $customer_status)) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Iqama Id/SSN is not valid'.strtolower($country_id)), 'status' => self::STATUS_ERROR), 200));
                }
                if ($lostmobile != $mobile) {
                    // CHECKINGIF THE MOBILE NUMBER PROVIDED IS ASSOCIATED WITH THE GIVEN IQAMA ID
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Iqama Id/SSN or mobile number is not valid'.strtolower($country_id)), 'status' => self::STATUS_ERROR), 200));
                }
            } else {
                // if there is no card registered on this iqama id then the iqama id is not valid
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Iqama Id/SSN is not valid'.strtolower($country_id)), 'status' => self::STATUS_ERROR), 200));
            }


            /********/
            // checking if the new iktissab id is new or not new
            // first we will check in cust live and then in cust_registration

            $stm_new = $conn->prepare('SELECT * FROM cust_live' . $country_table_suffix . ' WHERE C_id = ? AND cust_status = ?  ');
            // here $new_value is the new iktissab card id
            $stm_new->bindValue(1, $new_value);
            $stm_new->bindValue(2, 'N');
            $stm_new->execute();
            $newdata = $stm_new->fetchAll();
            // Now here
            if ($newdata) {
                // $stm_new = $conn->prepare('SELECT C_id FROM cust_staging_live' . $country_table_suffix . ' WHERE C_id = ?   ');
                // $stm_new->bindValue(1, $new_value);
                // $stm_new->execute();
                // $newdata = '';
                // $newdata = $stm_new->fetchAll();
                // if ($newdata) {
                // now if this card in presend in the staging this means we cannot replace it.
                //    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Your new Iktissab card is invalid'), 'status' => self::STATUS_OK), 200));
                //  } else {

                $stm_new = $conn->prepare('SELECT C_id FROM cust_registration' . $country_table_suffix . ' WHERE C_id = ?   ');
                $stm_new->bindValue(1, $new_value);
                $stm_new->execute();
                $newdata = $stm_new->fetchAll();
                if ($newdata) {
                    // if data is present in new registration table
                    // this means that this card is already applied for registration and we cannot process it .
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Your new Iktissab card is invalid'), 'status' => self::STATUS_OK), 200));
                }
                //}
            } else {
                // Returning false means that the card will not be processed further
                // as it is necessary to have the card present in the cust_live and it must be new
                // to process it.
                // $message = 'InvalidIqamaId';
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Your new Iktissab card is invalid'), 'status' => self::STATUS_OK), 200));

            }
            /********/

            // first check if the iktissab card in present in the
            // also check if the current iktissab id any request is pending or in process
            // if it is pending the or in process then we cannot make a new change request here

            // 0 if the request added by user for updating
            $process_init = 0;
            // 1 if the request has been taken by iktissab team and is in process
            $process_start = 1;

            $stm = $conn->prepare('SELECT C_id,process FROM cust_registration_update' . $country_table_suffix . '  WHERE C_id = ? AND ( process = ? OR process = ? ) 
             AND field IN (\'lostcard\',\'cname\',\'mobile\',\'iqamassn\')
            ');
            // here the lostold_value comprize of iktisssab id which is retrive from using iqama value provided by the user
            // we will keep the

            $stm->bindValue(1, $lostold_value);
            $stm->bindValue(2, $process_init);
            $stm->bindValue(3, $process_start);
            $stm->execute();
            $result = $stm->fetch();
            //print_r($result);

            $result['C_id'];
            if ($result['C_id'] != "") {
                if ($result['process'] == 1) {
                    // $message = 'AlreadyMadeChangeRequestInProcessToUpdate';
                    $process = 1;
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('You have already make a change request and is in process to update. Hence cannot make a new request'), 'status' => self::STATUS_OK), 200));
                } else {
                    //$message = 'AlreadyMadeChangeRequest';
                    $process = 0;
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('You have already make a change request.Hence cannot make a new request'), 'status' => self::STATUS_OK), 200));
                }
            } else {
                try {


                    $stm = $conn->prepare('SELECT C_id , process FROM cust_registration_update' . $country_table_suffix . ' 
                     WHERE C_id != ? AND ( process = ? OR process = ? ) AND new_value = ? 
                       AND field IN (\'lostcard\')
                    ');
                    // here the lostold_value comprize of iktisssab id which is retrive from using iqama value provided by the user
                    // we will keep the

                    $stm->bindValue(1, $lostold_value);
                    $stm->bindValue(2, $process_init);
                    $stm->bindValue(3, $process_start);
                    $stm->bindValue(4, $new_value);
                    $stm->execute();
                    $result_in = $stm->fetch();



                    if($result_in)
                    {
                        return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Your new Iktissab card is invalid'), 'status' => self::STATUS_ERROR), 200));
                    }
                    else
                    {
                        $process = 0;
                        $queryBuilder = $conn->createQueryBuilder();
                        $stm = $queryBuilder
                            ->insert('cust_registration_update' . $country_table_suffix)
                            ->values(
                                array(
                                    'C_id' => '?', 'field' => '?', 'old_value' => '?',
                                    'new_value' => '?', 'date_time' => '?', 'process' => '?',
                                    'comments' => '?', 'mobile' => '?', 'ID_no' => '?',
                                )
                            )
                            ->setParameter(0, $lostold_value)
                            ->setParameter(1, $field)
                            ->setParameter(2, $lostold_value)
                            ->setParameter(3, $new_value)
                            ->setParameter(4, $date_time)
                            ->setParameter(5, $process)
                            ->setParameter(6, $comments)
                            ->setParameter(7, $mobile)
                            ->setParameter(8, $iqamaid);
                        $upd_lostcard = $stm->execute();

                        $lost_cared_inserted_id = $conn->lastInsertId();// $upd_lostcard->insert_id;
                        if ($upd_lostcard == 1) {
                            $stm_lostcard_sp = $conn->prepare("SET NOCOUNT ON EXEC cust_registration_update_sp".$country_table_suffix." @c_id = :cid , @field = :field  ");
                            $stm_lostcard_sp->bindValue("cid",$lostold_value);
                            $stm_lostcard_sp->bindValue("field",'lostcard' );
                            // todo:sohail restore commented line here
                            $stm_lostcard_sp->execute();
                            $result_lost_card = $stm_lostcard_sp->fetchAll();
                            $result_lostcard_upd = $result_lost_card[0]['result'];
                            // print_r($result_lost_card[0]['result']);exit;
                            if($result_lostcard_upd == 1)
                            {
                                $C_id       = $lostold_value;
                                $Comments   = "Record added";
                                $Status     = "Update lostcard";
                                $logValues  =  array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                                $this->createLogs($request, $logValues);
                                return $this->handleView( $this->view( array('success' => true, 'message' => $this->get('translator')->trans('Your request has been added for approval'.$stm_lostcard_upd), 'status' => self::STATUS_OK), 200));
                            }
                            else
                            {
                                $C_id       = $lostold_value;
                                $Comments   = "Unable to add record";
                                $Status     = "Update lostcard";
                                $logValues  =  array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                                $this->createLogs($request, $logValues);
                                // Now deleted the record from the cust_registration table.
                                // so that user will able to add the record again latter time
                                $stmt   = $conn->prepare("DELETE FROM cust_registration_update".$country_table_suffix." where Rowid = :id ");
                                $params = array('id' => $lost_cared_inserted_id);
                                $stmt->execute($params);
                                $data = array('success' => false, 'message' => $this->get('translator')->trans('You have already make a change request and is in process to update. Hence cannot make a new request'), 'status' => self::STATUS_OK);
                                $view = $this->view($data, 200);
                                return $this->handleView($view);
                            }
                        } else {
                            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
                        }
                    }
                } catch (\Exception $e) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
                }
            }
        } catch (\Exception $e) {
            // $message = 'InvalidException';
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }


    /*
    * @return \Symfony\Component\HttpFoundation\Response
    *
    */
    public function postUpdate_user_detailAction(Request $request)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }

        try
        {
            /*****************/
            // $request      = Request::createFromGlobals();v
            $country_id = $this->countryPrefix($request);
            $country_table_suffix = $this->tablePrefix($request);
            $language = $this->getLocalParam($request);    // strtoupper($request->getLocale());
            $conn = $this->getConnEntityManager(); //

            /*$dataJson = '[{  "C_id":"92922999",
                            "field":"street",
                            "new_value":"aaa",
                            "old_value":"aaa",
                            "comments":"testing testing tesiting"

                         } ,
                         {  "C_id":"92922296",
                            "field":"area",
                            "new_value":"aaa",
                            "old_value":"aaa",
                            "comments":"testing testing tesiting"

                         } ,
                         {  "C_id":"92922296",
                            "field":"email",
                            "new_value":"aaa",
                            "old_value":"aaa",
                            "comments":"testing testing tesiting"

                         }
                         ]';*/
            $dataJson = $request->getContent();
            $data_new = json_decode($dataJson, true);
            $my_array = array();
            try {
                $i = 0;
                foreach ($data_new as $data) {
                    $flag_valid = 1;
                    $input_data = $data;
                    $C_id = $input_data['C_id'];
                    /*****************************/
                    // check email
                    $email = trim($input_data['field']);
                    // exit;
                    if ($email == 'email') {
                        $emailAllreadyExist = $this->Emailexist(trim($input_data['new_value']), $language, $C_id);
                        //print_r($emailAllreadyExist);


                        if ($emailAllreadyExist['success'] == false) {
                            // checking status error if STATUS_ERROR is set
                            if ($emailAllreadyExist['status'] != 1) {
                                $success = false;
                                $flag_valid = 1;
                            } else {
                                // status is 0 means there is error on the function
                                // so flag_valid is set to 0 not to process
                                $flag_valid = 0;
                            }
                        }
                        if ($emailAllreadyExist['success'] == true) {
                            $success = false;
                            //$message = 'ThisEmailIsAlreadyRegistered';
                            $message = $this->get('translator')->trans('This email is already registered before please enter a valid email');
                            $status = self::STATUS_ERROR;
                            $data = array('success' => $success, 'message' => $message, 'status' => $status);
                            $flag_valid = 0;
                        }
                    }

                    /*****************************/

                    $data_validation = $this->validateCard($C_id, strtolower($country_id));
                    if ($data_validation['valid'] == false) {
                        return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
                    }

                    $field = trim($input_data['field']);
                    $old_value = trim($input_data['old_value']);
                    $new_value = trim($input_data['new_value']);
                    // currernt date tieme
                    $date_time = date('Y-m-d h:i:s');
                    $comments = trim($input_data['comments']);

                    /*****************************/
                    if ($flag_valid == 1) {
                        try {
                            $stm_new = $conn->prepare('SELECT * FROM cust_registration_update' . $country_table_suffix . ' WHERE C_id = ? AND field = ?  ');
                            //here $new_value is the new iktissab card id
                            $stm_new->bindValue(1, $C_id);
                            $stm_new->bindValue(2, $field);
                            $stm_new->execute();
                            $newdata = $stm_new->fetch();
                            if ($newdata) {
                                $data_values = array(
                                    $process = 3,
                                    $C_id = $C_id,
                                    $field = $field
                                );
                                //print_r($data_values);
                                $stm = $conn->executeUpdate('UPDATE cust_registration_update' . $country_table_suffix . ' SET  
                                                            process    = ?
                                                            WHERE C_id = ?  AND field = ? ', $data_values);
                            }
                        } catch (\Exception $e) {
                            $data = array('success' => false, 'message' => $this->get('translator')->trans('Record has not been updated'), 'status' => self::STATUS_ERROR);
                            $view = $this->view($data, 200);
                            return $this->handleView($view);
                        }
                        /*****************************/
                        $process = 0;
                        $queryBuilder = $conn->createQueryBuilder();
                        $stm = $queryBuilder
                            ->insert('cust_registration_update' . $country_table_suffix)
                            ->values(
                                array
                                (
                                    'C_id' => '?',
                                    'field' => '?',
                                    'old_value' => '?',
                                    'new_value' => '?',
                                    'date_time' => '?',
                                    'process' => '?',
                                    'comments' => '?',
                                )
                            )
                            ->setParameter(0, $C_id)
                            ->setParameter(1, $field)
                            ->setParameter(2, $old_value)
                            ->setParameter(3, $new_value)
                            ->setParameter(4, $date_time)
                            ->setParameter(5, $process)
                            ->setParameter(6, $comments);
                        $val = $stm->execute();
                        // echo $val = $val ."____". $val;
                        if ($val == 1) {
                            $my_array[$i] = $field;
                            $my_arr = $my_arr . '--' . $my_array[$i];
                            // updd
                            $stm_user_details_sp = $conn->prepare("SET NOCOUNT ON EXEC cust_registration_update_sp".$country_table_suffix." @c_id = :cid , @field = :field  ");
                            $stm_user_details_sp->bindValue("cid",$C_id);
                            $stm_user_details_sp->bindValue("field", $field );
                            $stm_user_details_sp->execute();

                            $result_user_details_sp  = $stm_user_details_sp->fetchAll();
                            $stm_user_details_sp_upd = $result_user_details_sp[0]['result'];


                            if($stm_user_details_sp_upd == 1)
                            {
                                $C_id       =  $C_id;
                                $Comments   =  "Record added";
                                $Status     =  $field;
                                $logValues  =  array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                                $this->createLogs($request, $logValues);
                            }
                            else
                            {
                                $C_id       = $C_id;
                                $Comments   = "Unable to add record";
                                $Status     = $field;
                                $logValues  =  array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                                $this->createLogs($request, $logValues);
                                // Now deleted the record from the cust_registration table.
                                // so that user will able to add the record again latter time
                                // $stmt   = $conn->prepare("DELETE FROM cust_registration_update".$country_table_suffix." where C_id = :C_id ");
                                // $params = array('C_id' => $C_id);
                                // $stmt->execute($params);
                                $data = array('success' => false, 'message' => $this->get('translator')->trans('Unable to process your request.Please try later'), 'status' => self::STATUS_OK);
                                $view = $this->view($data, 200);
                                return $this->handleView($view);
                            }
                        }
                    } else {
                        $message_concatenated = $field;
                    }
                    $i++;
                }
                $success = true;
                $message = $this->get('translator')->trans('Your request has been submitted for field');
                //$message = 'YourRequestHasBeenSubmitted';
                $updated_fields = $my_arr;
                $unupdated_fields = $message_concatenated;
                $status = self::STATUS_OK;
                $data = array('success' => $success,
                    'message' => $message, 'update_fields' => $updated_fields, 'unupdate_fields' => $unupdated_fields, 'status' => $status);
                $view = $this->view($data, 200);
                return $this->handleView($view);
            } catch (\Exception $e) {
                $updated_fields = $my_arr;
                $data = array('success' => false,
                    'message' => $message, 'update_fields' => $updated_fields, 'unupdate_fields' => $message_concatenated, 'status' => self::STATUS_ERROR);
                $view = $this->view($data, 200);
                return $this->handleView($view);
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }

    /*
    * @return \Symfony\Component\HttpFoundation\Response
    *
    */
    public function postUpdate_user_emailAction(Request $request)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        try {
            /*****************/
            // $request      = Request::createFromGlobals();
            $country_id = $this->countryPrefix($request);
            $country_table_suffix = $this->tablePrefix($request);
            $language = $this->getLocalParam($request);    // strtoupper($request->getLocale());
            $conn = $this->getConnEntityManager(); // $em->getConnection();
            $dataJson = $request->getContent();
            $data_new = json_decode($dataJson, true);
            // print_r($data_new);exit;
            $my_array = array();
            try {
                $input_data = $data_new;

                $C_id = $input_data['C_id'];

                /*****************************/
                $data_validation = $this->validateCard($C_id, strtolower($country_id));
                if ($data_validation['valid'] == false) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
                }
                /*****************************/

                $emailAllreadyExist = $this->Emailexist(trim($input_data['new_value']), $language, $C_id);
                //print_r($emailAllreadyExist);exit;

                if ($emailAllreadyExist['success'] == false) {
                    // checking status error if STATUS_ERROR is set
                    if ($emailAllreadyExist['status'] != 1) {
                        return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
                    }

                }
                if ($emailAllreadyExist['success'] == true) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('This email is already registered before'), 'status' => self::STATUS_OK), 200));
                }
                $field = trim($input_data['field']);
                $old_value = trim($input_data['old_value']);
                $new_value = trim($input_data['new_value']);
                // currernt date tieme
                $date_time = date('Y-m-d h:i:s');
                $comments = trim($input_data['comments']);
                try {
                    $stm_new = $conn->prepare('SELECT * FROM cust_registration_update' . $country_table_suffix . ' WHERE C_id = ? AND field = ?  ');
                    //here $new_value is the new iktissab card id
                    $stm_new->bindValue(1, $C_id);
                    $stm_new->bindValue(2, $field);
                    $stm_new->execute();
                    $newdata = $stm_new->fetch();


                    if ($newdata) {
                        $data_values = array($process = 3, $C_id = $C_id, $field = $field);
                        //print_r($data_values);
                        // SET the prevous insertion to 3
                        $stm = $conn->executeUpdate('UPDATE cust_registration_update' . $country_table_suffix . ' SET  
                                                            process    = ?
                                                            WHERE C_id = ?  AND field = ? ', $data_values);
                    }
                } catch (\Exception $e) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Record has not been updated'), 'status' => self::STATUS_ERROR), 200));
                }
                /*****************************/
                $process = 0;
                $queryBuilder = $conn->createQueryBuilder();
                $stm = $queryBuilder
                    ->insert('cust_registration_update' . $country_table_suffix)
                    ->values(
                        array
                        (
                            'C_id' => '?', 'field' => '?', 'old_value' => '?', 'new_value' => '?',
                            'date_time' => '?', 'process' => '?', 'comments' => '?',
                        )
                    )
                    ->setParameter(0, $C_id)
                    ->setParameter(1, $field)
                    ->setParameter(2, $old_value)
                    ->setParameter(3, $new_value)
                    ->setParameter(4, $date_time)
                    ->setParameter(5, $process)
                    ->setParameter(6, $comments);
                 $ins_email = $stm->execute();

                $ins_email_last_insertedid = $conn->lastInsertId();
                if($ins_email  == true){

                    $stm_email_sp = $conn->prepare("SET NOCOUNT ON EXEC cust_registration_update_sp".$country_table_suffix." @c_id = :cid , @field = :field  ");
                    $stm_email_sp->bindValue("cid",$C_id);
                    $stm_email_sp->bindValue("field",'email' );
                    // todo:sohail restore commented line here
                    $stm_email_sp_upd = $stm_email_sp->execute();
                    $result_email_sp  = $stm_email_sp->fetchAll();
                    $stm_email_sp_upd = $result_email_sp[0]['result'];
                    if($stm_email_sp_upd == 1)
                    {
                        $C_id       = $C_id;
                        $Comments   = "Record add";
                        $Status     = "Update email";
                        $logValues  =  array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                        $this->createLogs($request, $logValues);
                        return $this->handleView( $this->view( array('success' => true, 'message' => $this->get('translator')->trans('Your request has been submitted'), 'status' => self::STATUS_OK), 200));
                    }
                    else
                    {
                        $C_id       = $C_id;
                        $Comments   = "Unable to add record";
                        $Status     = "Update email";
                        $logValues  =  array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                        $this->createLogs($request, $logValues);
                        // Now deleted the record from the cust_registration table.
                        // so that user will able to add the record again latter time
                        $stmt   = $conn->prepare("DELETE FROM cust_registration_update".$country_table_suffix." where Rowid = :id");
                        $params = array('id' => $ins_email_last_insertedid);
                        $stmt->execute($params);
                        $data = array('success' => false, 'message' => $this->get('translator')->trans('Unable to process your request.Please try later'), 'status' => self::STATUS_OK);
                        $view = $this->view($data, 200);
                        return $this->handleView($view);
                    }

                } else  {
                    return $this->handleView($this->view(array('success' => false ,
                        'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_OK), 200));
                }
            } catch (\Exception $e) {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }


    /*
    * @return \Symfony\Component\HttpFoundation\Response
    *
    */
    public function postUpdate_user_mobileAction(Request $request)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        try {
            /*****************/
            $country_id = $this->countryPrefix($request);
            $country_table_suffix = $this->tablePrefix($request);
            /************************/
            $conn = $this->getConnEntityManager();
            //// http://localhost:8080/iktserv2_2/web/app_dev.php/api/update_lost_card.json

            /*$dataJson = '{
                "C_id":"52922296",
                "field":"mobile" ,
                "old_value":"0583847093111" ,
                "new_value":"0583847094222",
                "comments":"testing testing tesiting" }';*/
            /*
            $dataJson = '{
                "C_id":"92922296",
                "field":"mobile" ,
                "old_value":"0583847092" ,
                "new_value":"0583302514",
                "comments":"testing testing tesiting" }';
            */

            $dataJson = $request->getContent();
            $data = json_decode($dataJson, true);

            $input_data = $data;
            $C_id = $input_data['C_id'];
            $field = $input_data['field'];
            $old_value = $input_data['old_value'];
            $new_value = $input_data['new_value'];
            // currernt date tieme
            $date_time = date('Y-m-d h:i:s');
            $comments = $input_data['comments'];
            $fields_array = array('mobile');
            if (!in_array($field, $fields_array)) {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Please enter valid field name'), 'status' => self::STATUS_ERROR), 200));
            }

            /*
            // dummp data for testing
            $iktissab_id = '92922294';
            $C_id        = 92922294;
            $field       = 'iqamassn';
            $old_value   = '2328160417';
            $new_value   = "new1@gmail.com";
            $date_time   =  "10-10-10";
            $comments    = "testing comments testing comments";
            */

            $data_validation = $this->validateCard($C_id, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }
            // validation for iqama ssn
            if ($country_id == 'EG') {
                if (!preg_match('/^[0-9]{14}$/', $old_value)) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Mobile number must be 14 digits for Egypt'), 'status' => self::STATUS_ERROR), 200));
                } else {
                    $old_mobile = $this->check_mobile_newuser_EG($old_value);
                }
            } else {
                // fon sa we make suffice emty
                if (!preg_match('/^[0-9]{10}$/', $old_value)) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Mobile must be 10 digits for Saudi Arabia'), 'status' => self::STATUS_ERROR), 200));
                } else {
                    $old_mobile = $this->check_mobile_newuser($old_value);
                }
            }


            if ($country_id == 'EG') {
                if (!preg_match('/^[0-9]{14}$/', $new_value)) {
                    $data = array('success' => false, 'message' => $this->get('translator')->trans('Mobile number must be 14 digits for Egypt'), 'status' => self::STATUS_ERROR);
                } else {
                    $new_mobile = $this->check_mobile_newuser_EG($new_value);
                }
            } else {
                // fon sa we make suffice emty
                if (!preg_match('/^[0-9]{10}$/', $new_value)) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Mobile number must be 10 digits for Saudi Arabia'), 'status' => self::STATUS_ERROR), 200));
                } else {
                    $new_mobile = $this->check_mobile_newuser($new_value);
                }
            }

            /*********/
            $new_mobile;

            // checking if the new mobile number is associated with another card or not
            $stm = $conn->prepare('SELECT C_id FROM cust_live' . $country_table_suffix . '  WHERE mobile = ? AND C_id != ? ');
            $stm->bindValue(1, $new_mobile);
            $stm->bindValue(2, $C_id);
            $stm->execute();
            $result = $stm->fetchAll();

            if ($result) {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('The new mobile number is already associated with another iktissab card'), 'status' => self::STATUS_ERROR), 200));
            }
            $queryBuilder = $conn->createQueryBuilder();
            // first check if the iktissab card in present in the
            // also check if the current iktissab id any request is pending or in process
            // if it is pending the or in process then we cannot make a new change request here

            // 0 if the request added by user for updating
            $process_init = 0;
            // 1 if the request has been taken by iktissab team and is in process
            $process_start = 1;

            $stm = $conn->prepare('SELECT C_id,process FROM cust_registration_update' . $country_table_suffix . '  WHERE C_id = ? AND ( process = ? OR process = ? )
             AND field IN (\'lostcard\',\'cname\',\'mobile\',\'iqamassn\')
             ');
            $stm->bindValue(1, $C_id);
            $stm->bindValue(2, $process_init);
            $stm->bindValue(3, $process_start);

            $stm->execute();
            $result = $stm->fetch();
            $result['C_id'];
            if ($result['C_id'] != "") {
                if ($result['process'] == 1) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('You have already make a change request and is in process to update. Hence cannot make a new request'), 'status' => self::STATUS_OK), 200));
                    $view = $this->view($data, 200);
                    return $this->handleView($view);
                } else {
                    $data = array('success' => false, 'message' => $this->get('translator')->trans('You have already make a change request.Hence cannot make a new request'), 'status' => self::STATUS_OK);
                    return $this->handleView($this->view($data, 200));
                }
            }
            else
            {
                try {
                    // GET MOBILE NUMBER AND IQAMA OF THE USER
                    //
                    $mob_iqama_data = $this->getMobIqamaId($C_id , $country_table_suffix );
                    $mobile_user = trim($mob_iqama_data['mobile']);
                    $iqama_user  = trim($mob_iqama_data['ID_no']);
                    $process = 0;
                    $stm = $queryBuilder->insert('cust_registration_update' . $country_table_suffix)
                        ->values(
                            array('C_id' => '?', 'field' => '?', 'old_value' => '?', 'new_value' => '?',
                                'date_time' => '?', 'process' => '?', 'comments' => '?', 'mobile' => '?','ID_no' => '?',)
                        )
                        ->setParameter(0, $C_id)
                        ->setParameter(1, $field)
                        ->setParameter(2, $old_mobile)
                        ->setParameter(3, $new_mobile)
                        ->setParameter(4, $date_time)
                        ->setParameter(5, $process)
                        ->setParameter(6, $comments)
                        ->setParameter(7, $mobile_user)
                        ->setParameter(8, $iqama_user);

                    $upd_mobile = $stm->execute();
                    //print_r($upd_mobile);
                    $last_mobile_inserted_id = $conn->lastInsertId();

                    if( $upd_mobile == 1) {
                        // mob
                        $stm_mobile_sp = $conn->prepare("SET NOCOUNT ON EXEC cust_registration_update_sp".$country_table_suffix." @c_id = :cid , @field = :field  ");
                        $stm_mobile_sp->bindValue("cid",$C_id);
                        $stm_mobile_sp->bindValue("field",'mobile' );
                        // todo:sohail restore commented line here
                        $stm_mobile_sp->execute();
                        $result_mobile     = $stm_mobile_sp->fetchAll();
                        $result_mobile_sp_upd = $result_mobile[0]['result'];

                        if($result_mobile_sp_upd == 1)
                        {
                            $C_id       = $C_id;
                            $Comments   = "Record added ";
                            $Status     = "Update mobile";
                            $logValues  =  array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                            $this->createLogs($request, $logValues);
                            return $this->handleView( $this->view( array('success' => true, 'message' => $this->get('translator')->trans('Your request has been added for approval'), 'status' => self::STATUS_OK), 200));
                        }
                        else
                        {
                            $C_id       = $C_id;
                            $Comments   = "Unable to add record";
                            $Status     = "Update mobile";
                            $logValues  =  array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                            $this->createLogs($request, $logValues);
                            // Now deleted the record from the cust_registration table.
                            // so that user will able to add the record again latter time
                            $stmt   = $conn->prepare("DELETE FROM cust_registration_update".$country_table_suffix." where Rowid = :id ");
                            $params = array('id' => $last_mobile_inserted_id);
                            // sss$stmt->execute($params);
                            $data = array('success' => false, 'message' => $this->get('translator')->trans('You have already make a change request and is in process to update. Hence cannot make a new request'.$result_mobile_sp_upd), 'status' => self::STATUS_OK);
                            $view = $this->view($data, 200);
                            return $this->handleView($view);
                        }

                    } else {
                        return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
                    }

                } catch (\Exception $e) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
                }
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }


    /*
    * @return \Symfony\Component\HttpFoundation\Response
    *
    */
    public function postUpdate_user_nameAction(Request $request)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        try {
            // $em = $this->getDoctrine()->getManager("default2");
            /*****************/
            // $request    = Request::createFromGlobals();
            $country_id = $this->countryPrefix($request); // strtoupper($request->headers->get('country_id'));
            $language = $this->getLocalParam($request);
            $country_table_suffix = $this->tablePrefix($request);
            /************************/
            $conn = $this->getConnEntityManager();//$em->getConnection();
            ////  http://localhost:8080/iktserv2_2/web/app_dev.php/api/update_lost_card.json
            ////  $dataJson   = '{ "C_id":"92922296", "field":"cname" , "old_value":"test test" , "new_value":"test name new", "comments":"testing testing tesiting"}';
            $dataJson = $request->getContent();
            //  print_r($dataJson);
            $data = json_decode($dataJson, true);

            $input_data = $data;
            $C_id = $input_data['C_id'];
            $field = $input_data['field'];

            $fields_array = array('cname');
            if (!in_array($field, $fields_array)) {
                $data = array('success' => false, 'message' => $this->get('translator')->trans('Please enter valid field name'), 'status' => self::STATUS_ERROR);
                $view = $this->view($data, 200);
                return $this->handleView($view);
            }

            $data_validation = $this->validateCard($C_id, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }


            $field = $input_data['field'];
            $old_value = $input_data['old_value'];
            $new_value = $input_data['new_value'];
            // currernt date tieme
            $date_time = date('Y-m-d h:i:s');
            $comments = $input_data['comments'];

            /*
            // dummp data for testing
            $iktissab_id = '92922294';
            $C_id        = 92922294;
            $field       = 'iqamassn';
            $old_value   = '2328160417';
            $new_value   = "new1@gmail.com";
            $date_time   =  "10-10-10";
            $comments    = "testing comments testing comments";
            */
            //$new_value = "sohaikhan";
            $new_value_array = explode(" ", $new_value);
            $arr_length = sizeof($new_value_array);
            if ($arr_length < 2) {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans("Name must be in atleast two parts"), 'status' => self::STATUS_ERROR), 200));
            }

            /*************/
            /*
            // this value must be provided by user of the service
            $stm  = $conn->prepare('SELECT C_id,cname FROM cust_live'.$country_table_suffix.'  WHERE C_id = ?');
            $stm->bindValue(1, $C_id);
            $stm->execute();
            $result = $stm->fetch();
            if($result)
            {
                $old_value = $result['cname'];
            }
            else
            {
                $old_value = '';
            }
            */
            /*************/
            $queryBuilder = $conn->createQueryBuilder();
            // first check if the iktissab card in present in the
            // also check if the current iktissab id any request is pending or in process
            // if it is pending the or in process then we cannot make a new change request here

            // 0 if the request added by user for updating
            $process_init = 0;
            // 1 if the request has been taken by iktissab team and is in process
            $process_start = 1;

            $stm = $conn->prepare('SELECT C_id,process FROM cust_registration_update' . $country_table_suffix . '  WHERE C_id = ? AND ( process = ? OR process = ? )
             AND field IN (\'lostcard\',\'cname\',\'mobile\',\'iqamassn\')
             ');
            $stm->bindValue(1, $C_id);
            $stm->bindValue(2, $process_init);
            $stm->bindValue(3, $process_start);
            $stm->execute();
            $result = $stm->fetch();
            $result['C_id'];

            if ($result['C_id'] != "") {
                if ($result['process'] == 1)
                {
                    $message = $this->get('translator')->trans('You have already make a change request and is in process to update. Hence cannot make a new request');
                    //$message = 'AlreadyMadeChangeRequestInProcessToUpdate';
                    $data = array('success' => false, 'message' => $message, 'status' => self::STATUS_OK);
                    return $this->handleView($this->view($data, 200));
                } else {
                    $message = $this->get('translator')->trans('You have already make a change request.Hence cannot make a new request');
                    // $message = 'AlreadyMadeChangeRequest';
                    return $this->handleView($this->view(array('success' => false, 'message' => $message, 'status' => self::STATUS_OK), 200));
                }
            } else {
                try {
                    // GET MOBILE NUMBER AND IQAMA OF THE USER
                    //
                    $mob_iqama_data = $this->getMobIqamaId($C_id , $country_table_suffix );
                    $mobile_user = trim($mob_iqama_data['mobile']);
                    $iqama_user  = trim($mob_iqama_data['ID_no']);

                    $process = 0;
                    $stm = $queryBuilder
                        ->insert('cust_registration_update' . $country_table_suffix)
                        ->values(
                            array(
                                'C_id'    => '?', 'field'    => '?', 'old_value' => '?', 'new_value' => '?', 'date_time' => '?',
                                'process' => '?', 'comments' => '?','mobile'     => '?','ID_no' => '?',
                            )
                        )
                        ->setParameter(0, $C_id)
                        ->setParameter(1, $field)
                        ->setParameter(2, $old_value)
                        ->setParameter(3, $new_value)
                        ->setParameter(4, $date_time)
                        ->setParameter(5, $process)
                        ->setParameter(6, $comments)
                        ->setParameter(7, $mobile_user)
                        ->setParameter(8, $iqama_user);
                    $upd_name = $stm->execute();
                    $last_cname_insert_id = $conn->lastInsertId();
                    if( $upd_name == 1) {
                        $stm_cname_sp = $conn->prepare("SET NOCOUNT ON EXEC cust_registration_update_sp".$country_table_suffix." @c_id = :cid , @field = :field  ");
                        $stm_cname_sp->bindValue("cid",$C_id);
                        $stm_cname_sp->bindValue("field",'cname' );
                        $sp_update_cname      = $stm_cname_sp->execute();
                        $result_cname         = $stm_cname_sp->fetchAll();
                        $result_cname_sp_upd  = $result_cname[0]['result'];


                        if($result_cname_sp_upd == 1)
                        {
                            $C_id       = $C_id;
                            $Comments   = "Record added";
                            $Status     = "Update cname";
                            $logValues  = array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                            $this->createLogs($request, $logValues);

                            return $this->handleView( $this->view( array('success' => true, 'message' => $this->get('translator')->trans('Your request has been added for approval'), 'status' => self::STATUS_OK), 200));
                        }
                        else
                        {
                            $C_id       = $C_id;
                            $Comments   = "Unable to add record";
                            $Status     = "Update cname";
                            $logValues  = array('C_id' => $C_id ,'comments' => $Comments ,'status' => $Status );
                            $this->createLogs($request, $logValues);
                            // Now deleted the record from the cust_registration table.
                            // so that user will able to add the record again latter time
                            $stmt   = $conn->prepare("DELETE FROM cust_registration_update".$country_table_suffix." where Rowid = :id ");

                            $params = array('id' => $last_cname_insert_id);
                            $stmt->execute($params);
                            // $result_cname[0]['msg'];
                            $data = array('success' => false, 'message' => $this->get('translator')->trans('You have already make a change request and is in process to update. Hence cannot make a new request'), 'status' => self::STATUS_OK);
                            $view = $this->view($data, 200);
                            return $this->handleView($view);
                        }

                    }else {
                        return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Your request has not been added'), 'status' => self::STATUS_ERROR), 200));
                    }

                } catch (\Exception $e) {
                    //$message = 'RequestHasNotBeenAddedForApproval';
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Your request has not been added'), 'status' => self::STATUS_ERROR), 200));
                }
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Your request has not been added'), 'status' => self::STATUS_ERROR), 200));
        }
    }


    /**
     * @param Request $request
     * @param $iktissab_id
     * @return Response
     */

    public function getUserinfoAction(Request $request, $iktissab_id)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }

        $user_card = $this->get('security.token_storage')->getToken()->getUser()->getUsername();
        if($user_card != $iktissab_id)
           return $this->handleView($this->view(['success' => false, 'message' => 'Access Denied'], Response::HTTP_FORBIDDEN));


        $country_id = $this->countryPrefix($request);//strtoupper($request->headers->get('country_id'));
        $language = $this->getLocalParam($request); //strtoupper($request->getLocale());
        $country_id = $this->countryPrefix($request);


        if ($country_id == 'EG') {
            $stored_proc = '_egypt';
        }
        else
        {
            $stored_proc = '';
        }

        /************************/
        $data_validation = $this->validateCard($iktissab_id, strtolower($country_id));
        if ($data_validation['valid'] == false) {
            return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
        }
        /************************/

        // $request->headers->get('country_id');
        // { "C_id":"92922296" }
        $C_id = $iktissab_id;
        $conn = $this->getConnEntityManager();//$em->getConnection();
        try {
            $stm = $conn->prepare("EXEC get_cust_info" . $stored_proc . " @cid = :cid");
            $stm->bindValue("cid", $C_id);
            // customer_number_input;
            // $stm->bindValue(1, $C_id);
            // $stm->bindValue(2, $language);
            $stm->execute();
            $result = $stm->fetchAll();
            $users = $result;
            if ($users) {
                //$message = 'IktissabUserInformationDetails';
                $data = array('success' => true, 'message' => $this->get('translator')->trans('Iktissab user information details'),
                    'user' => $users[0], 'status' => self::STATUS_OK);
                echo $this->createJson($data);
                return new Response();
            } else {
                return $this->handleView($this->view(array('success' => false,
                    'message' => $this->get('translator')->trans('No record found'), 'status' => self::STATUS_OK), 200));

            }
        } catch (\Exception $e) {
            $message = $this->get('translator')->trans('An invalid exception occurred');
            //$message = 'InvalidException';
            $data = array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR);
            $view = $this->view($data, 200);
            return $this->handleView($view);
        }
    }


    /**
     * @param Request $request
     * @param $iktissab_id
     * @return Response
     */

    public function getUserdataAction(Request $request, $iktissab_id)
    {
		
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
		$country_id = $this->countryPrefix($request); // strtoupper($request->headers->get('country_id'));
        $language   = $this->getLocalParam($request); // strtoupper($request->getLocale());
        $country_id = $this->countryPrefix($request);
        if ($country_id == 'EG') {
            $stored_proc = '_egypt';
        } else {
            $stored_proc = '';
        }
        /************************/
        $data_validation = $this->validateCard($iktissab_id, strtolower($country_id));
        if ($data_validation['valid'] == false) {
            return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
        }
        /************************/
        // $request->headers->get('country_id');
        // { "C_id":"92922296" }
        $C_id = $iktissab_id;
        $conn = $this->getConnEntityManager();
        try {
            $stm = $conn->prepare("SET NOCOUNT ON EXEC get_cust_info" . $stored_proc . " @cid = :cid");
            $stm->bindValue("cid", $C_id);
            // customer_number_input;
            // customer_number_input;
            // $stm->bindValue(1, $C_id);
            // $stm->bindValue(2, $language);
            $stm->execute();
            $result = $stm->fetchAll();
            $users = $result;
            if ($users) {
                $data_userinfo[0] = $users[0]['ID_no'];
                $data_userinfo[1] = $users[0]['mobile'];

                //$message = 'IktissabUserInformationDetails';
                $data = array('success' => true, 'message' => $this->get('translator')->trans('Iktissab user information details'),
                    'user' => $data_userinfo, 'status' => self::STATUS_OK);
                echo $this->createJson($data);
                return new Response();
            }
            else
            {
                return $this->handleView($this->view(array('success' => false,
                    'message' => $this->get('translator')->trans('No record found'), 'status' => self::STATUS_OK), 200));
            }
        } catch (\Exception $e) {
            $message = $this->get('translator')->trans('An invalid exception occurred');
            //$message = 'InvalidException';
            $data = array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR);
            $view = $this->view($data, 200);
            return $this->handleView($view);
        }
    }


    /**
     * @param Request $request
     * @param $iktissab_id
     * @return Response
     */

    public function getCustomermonthtlysalesAction(Request $request, $iktissab_id)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        $country_id = $this->countryPrefix($request);//strtoupper($request->headers->get('country_id'));
        $language = $this->getLocalParam($request); //strtoupper($request->getLocale());
        $country_id = $this->countryPrefix($request);
        // $iktissab_id = '98239094';

        if ($country_id == 'EG') {
            $stored_proc = '_egypt';
        } else {
            $stored_proc = '';
        }

        /************************/
        $data_validation = $this->validateCard($iktissab_id, strtolower($country_id));
        if ($data_validation['valid'] == false) {
            return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
        }
        /************************/

        //$request->headers->get('country_id');
        //{ "C_id":"92922296" }
        $C_id = $iktissab_id;
        $conn = $this->getConnEntityManager();//$em->getConnection();
        try {
            $stm = $conn->prepare("SET NOCOUNT ON EXEC get_customer_monthly_sales".$stored_proc." @customer_id = :customer_id");
            $stm->bindValue("customer_id", $C_id);
            // customer_number_input;
            // $stm->bindValue(1, $C_id);
            // $stm->bindValue(2, $language);
            $stm->execute();
            $result = $stm->fetchAll();

            $data_user = $result;
            if ($data_user) {
                //$message = 'IktissabUserInformationDetails';
                $data = array('success' => true, 'message' => $this->get('translator')->trans('Iktissab customer monthly sales information'),
                    'data_user' => $data_user, 'status' => self::STATUS_OK);
                echo $this->createJson($data);
                return new Response();
            } else {
                return $this->handleView($this->view(array('success' => false,
                    'message' => $this->get('translator')->trans('No record found'), 'status' => self::STATUS_OK), 200));

            }
        } catch (\Exception $e) {
            // $message = $this->get('translator')->trans('An invalid exception occurred');
            // $message = 'InvalidException';
            $data = array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR);
            $view = $this->view($data, 200);
            return $this->handleView($view);
        }
    }


    /**
     * @param Request $request
     * @param $iktissab_id
     * @return Response
     */

    public function getCustomertop5itemsAction(Request $request, $iktissab_id)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        $country_id = $this->countryPrefix($request);//strtoupper($request->headers->get('country_id'));
        $language = $this->getLocalParam($request); //strtoupper($request->getLocale());
        $country_id = $this->countryPrefix($request);


        if ($country_id == 'EG') {
            $stored_proc = '_egypt';
        } else {
            $stored_proc = '';
        }
        $stored_proc = '';

        /************************/
        $data_validation = $this->validateCard($iktissab_id, strtolower($country_id));
        if ($data_validation['valid'] == false) {
            return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
        }
        /************************/

        //$request->headers->get('country_id');
        //{ "C_id":"92922296" }
        $C_id = $iktissab_id;

        $conn = $this->getConnEntityManager();//$em->getConnection();
        try {
            $stm = $conn->prepare("SET NOCOUNT ON EXEC get_customer_top_5_items @c_id = :c_id ");

            $stm->bindValue("c_id", $C_id);

            // customer_number_input;
            // $stm->bindValue(1, $C_id);
            // $stm->bindValue(2, $language);
            $stm->execute();
            $result = $stm->fetchAll();
            $data_user = $result;
            if ($data_user) {
                //$message = 'IktissabUserInformationDetails';
                $data = array('success' => true, 'message' => $this->get('translator')->trans('Iktissab customer top 5 purchase items'),
                    'data_user' => $data_user, 'status' => self::STATUS_OK);
                echo $this->createJson($data);
                return new Response();
            } else {
                return $this->handleView($this->view(array('success' => false,
                    'message' => $this->get('translator')->trans('No record found'), 'status' => self::STATUS_OK), 200));

            }
        } catch (\Exception $e) {
            // $message = $this->get('translator')->trans('An invalid exception occurred');
            // $message = 'InvalidException';
            $data = array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR);
            $view = $this->view($data, 200);
            return $this->handleView($view);
        }
    }


    /**
     * @param Request $request
     * @param $iktissab_id
     * @param $iqamaid
     * @return Response
     */
    public function getSendsmsAction(Request $request, $iktissab_id, $iqamaid)
    {
        try
        {
            if (!$this->isRoleUser()) {
                return $this->unAuthorizedResponse;
            }

            $country_id = $this->countryPrefix($request); //strtoupper($request->headers->get('country_id'));
            $language = $this->getLocalParam($request); //strtoupper($request->getLocale());

            $country_table_suffix = $this->tablePrefix($request);
            /***************/
            if ($country_id == 'EG')
            {
                if (!preg_match('/^[0-9]{14}$/', $iqamaid)) {
                    //$success = 'INVALID_DATA';
                    $success = false;
                    $status = self::STATUS_ERROR;
                    $message = $this->get('translator')->trans('Iqama Id/SSN must be 14 digits for Egypt');
                    //$message = 'IqamaIdSSNMustBe14Digits';
                    $data = array('success' => $success, 'message' => $message, 'status' => $status);
                    $view = $this->view($data, 200);
                    return $this->handleView($view);
                }
            } else {
                if (!preg_match('/^[0-9]{10}$/', $iqamaid)) {
                    // $success = 'INVALID_DATA';

                    $success = false;
                    $status = self::STATUS_ERROR;
                    $message = $this->get('translator')->trans('Iqama Id/SSN must be 10 digits for Saudi Arabia');
                    //$message = 'IqamaIdSSNMustBe10Digits';

                    $data = array('success' => $success, 'message' => $message, 'status' => $status);
                    $view = $this->view($data, 200);
                    return $this->handleView($view);
                }
            }
            if ($country_id == 'EG') {
                $country_table_suffix = '_EG';
                if (!preg_match('/^[0-9]{8}$/', $iktissab_id)) {
                    //$success = 'INVALID_DATA';
                    $success = false;
                    $status = self::STATUS_ERROR;
                    $message = $this->get('translator')->trans('Please enter valid iktissab card number');
                    //$message = 'InvalidIktissabCardNumber';
                    $data = array('success' => $success,
                        'message' => $message, 'status' => $status);
                    $data = $data;
                    $view = $this->view($data, 200);
                    return $this->handleView($view);
                    // Error
                } else {
                    $first_ch = substr($iktissab_id, 0, 1);
                    if ($first_ch != 5) {
                        $message = $this->get('translator')->trans('Iktissab card number must start with 5 for egypt');
                        //$message = 'IktissabCardStartWith5ForEgypt';
                        //$success = 'INVALID_DATA';
                        $success = false;
                        $status = self::STATUS_ERROR;
                        $data = array('success' => $success, 'message' => $message, 'status' => $status);
                        $view = $this->view($data, 200);
                        return $this->handleView($view);
                    }
                }
            } else {
                // fon sa we make suffice emty
                if (!preg_match('/^[0-9]{8}$/', $iktissab_id)) {
                    //$success = 'INVALID_DATA';
                    $success = false;
                    $status = self::STATUS_ERROR;
                    $message = $this->get('translator')->trans('Please enter valid iktissab card number');
                    //$message = 'InvalidIktissabCardNumber';
                    $data = array('success' => $success,
                        'message' => $message, 'status' => $status);
                    $data = $data;
                    $view = $this->view($data, 200);
                    return $this->handleView($view);
                } else {
                    $first_ch = substr($iktissab_id, 0, 1);
                    if ($first_ch != 9) {
                        $message = $this->get('translator')->trans('Iktissab card number must start with 9 for Saudi arabia');
                        //$message = 'IktissabCardMustStartWith9ForSaudiArabia';
                        // $success = 'INVALID_DATA';
                        $success = false;
                        $status = self::STATUS_ERROR;
                        $data = array('success' => $success, 'message' => $message, 'status' => $status);
                        $view = $this->view($data, 200);
                        return $this->handleView($view);
                    }
                }
            }
            /***************/
            $url = "http://www.mobilywebservices.com/SMSWebService/SMSIntegration.asmx?wsdl";
            $sms = new SoapClient($url);
            //die();
            //rec_mobile, string msg, string acct_code, string acct_pwd, string id_no, string app_type
            /******/
            // get customer name using iktissab

            $language = $this->getLocalParam($request); // strtoupper($request->getLocale());
            $country_id = $this->countryPrefix($request); //strtoupper($request->headers->get('country_id'));


            if ($country_id == 'EG') {
                $country_table_suffix = '_EG';
                // egypt mobily credentials
                $data_credential = $this->mobileCredentials($country_table_suffix);
            } else {
                $country_table_suffix = '';
                $data_credential = $this->mobileCredentials($country_table_suffix);
                // SAUDI ARABIA mobily credentials
            }

            $mobile_crdn = $data_credential["mobile_crdn"];
            $password_crdn = $data_credential["password_crdn"];
            $sender_crdn = $data_credential["sender_crdn"];


            $em = $this->getDoctrine()->getManager("default2");
            $connection = $em->getConnection();
            $C_id = $iktissab_id;
            $ssn = $iqamaid;   //'2328160417';
            $sql = $connection->prepare('SELECT C_id ,cname , lang , ID_no , mobile,pin  FROM cust_live' . $country_table_suffix . ' WHERE C_id = ?   ');
            // todoo: need to add pin code in the query also
            $sql->bindValue(1, $C_id);
            $sql->execute();
            $result = $sql->fetchAll();
            if ($result) {
                $data_name = trim($result[0]['cname']);
                $data_lang = trim($result[0]['lang']);
                $data_mobile = trim($result[0]['mobile']);
                $data_id_no = trim($result[0]['ID_no']);
                if ($data_id_no != $ssn) {
                    $message = $this->get('translator')->trans('Invalid Iqama Id/SSN number'.strtolower($country_id));
                    //$message = 'InvalidIqamaId';
                    $success = false;
                    $status = self::STATUS_ERROR;
                    $data = array('success' => $success, 'message' => $message, 'status' => $status);
                    $view = $this->view($data, 200);
                    return $this->handleView($view);
                }

                // todo: here we will modifiy it when the pincode field is added in the cust_live view from nizam
                $data_pin = $result[0]['pin'];
                if ($country_table_suffix == "_EG") {
                    $mobile = $this->check_mobile_EG($data_mobile);
                } else {
                    // here we process the mobile number retrieved from the database
                    $mobile = $this->check_mobile($data_mobile);
                }

                if ($data_lang == 'E') {
                    $message = "Dear Customer," . " ( " . $data_name . " ) ," .'Your pincode for iktissab card' . " ( " . $data_pin . " )";
                } elseif ($data_lang == 'A') {
                    $message = 'عميلنا العزيز' . " ( " . $data_name . " ), " .'الرقم السري لبطاقة اكتساب هو'." ( " . $data_pin . " )";
                }

                // $message = iconv("UTF-8", "windows-1256", $message);
                //  die();
                /******/
                // $mobile   = "test";
                // $password = "test";
                // $sender   = "";

                $numbers = $mobile; // "00966583847092"; //
                // $numbers = "00201157115026";
                // todo: need to modify this comments it.
                //$numbers = "00966583847092";

                $MsgID = rand(1, 99999);
                $msg = $message;
                // $this->get('translator')->trans('test_message'); //"welcome to you in mobily.ws ,testing sms service";
                $timeSend = 0;
                $dateSend = 0;
                $deleteKey = 152485;
                $lang = 3;

                $sendSMSParam = array(
                    'userName' => $mobile_crdn,
                    'password' => $password_crdn,
                    'numbers' => $numbers,
                    'sender' => $sender_crdn,
                    'message' => $msg,
                    'dateSend' => $dateSend,
                    'timeSend' => $timeSend,
                    'deleteKey' => $deleteKey,
                    'messageId' => $MsgID,
                    'applicationType' => 'webservice',
                    'domainName' => ''
                );

                $sms_info = $sms->SendSMS($sendSMSParam);


                $xmlString = $sms_info->SendSMSResult;
                $xml = new SimpleXMLElement($xmlString);

                //print_r($xml);
                $send_status = $xml->Status;
                if ($send_status == "تم الإرسال") {

                    $message = $this->get('translator')->trans('You will recieve sms on your mobile number ****'). substr($numbers, 10, 14);
                    //$message = 'CustomerPinCodeSendSuccessfully';
                    $status = self::STATUS_OK;
                    $success = true;
                    $data = array('success' => $success, 'message' => $message, 'status' => $status);
                    $view = $this->view($data, 200);
                    return $this->handleView($view);
                } else {
                    $message = $this->get('translator')->trans('Customer password not sent');
                    //$message = 'CustomerPinCodeNotSend';
                    $success = false;
                    $status = self::STATUS_OK;
                    $data = array('success' => $success, 'message' => $message, 'status' => $status);
                    $view = $this->view($data, 200);
                    return $this->handleView($view);
                }
            } else {
                $message = $this->get('translator')->trans('Invalid Iqama Id/SSN number'.strtolower($country_id));
                //$message = 'InvalidIqamaId';
                $success = false;
                $status = self::STATUS_ERROR;
                $data = array('success' => $success, 'message' => $message, 'status' => $status);
                $view = $this->view($data, 200);
                return $this->handleView($view);
            }

        } catch (\Exception $e) {
            $message = $this->get('translator')->trans('Customer password not sent');
            //$message = 'CustomerPasswordNotSend';
            $success = false;
            $status = self::STATUS_ERROR;
            $data = array('success' => $success, 'message' => $message, 'status' => $status);
            $view = $this->view($data, 200);
            return $this->handleView($view);
        }
    }


    /**
     * @param Request $request
     * @param $iktissab_id
     * @return Response
     */
    public function getOptCodeAction(Request $request, $iktissab_id)
    {

        // todo:need to enalble the authentication
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        try {
            $country_id = $this->countryPrefix($request); //strtoupper($request->headers->get('country_id'));
            $language   = $this->getLocalParam($request); //strtoupper($request->getLocale());

            $country_table_suffix = $this->tablePrefix($request);
            /***************/
            if ($country_id == 'EG') {
                $country_table_suffix = '_EG';
                if (!preg_match('/^[0-9]{8}$/', $iktissab_id)) {
                    //$success = 'INVALID_DATA';
                    $success = false;
                    $status = self::STATUS_ERROR;
                    $message = $this->get('translator')->trans('Please enter valid iktissab card number');
                    //$message = 'InvalidIktissabCardNumber';
                    $data = array('success' => $success,
                        'message' => $message, 'status' => $status);
                    $data = $data;
                    $view = $this->view($data, 200);
                    return $this->handleView($view);
                    // Error
                } else {
                    $first_ch = substr($iktissab_id, 0, 1);
                    if ($first_ch != 5) {
                        $message = $this->get('translator')->trans('Iktissab card number must start with 5 for egypt');
                        //$message = 'IktissabCardStartWith5ForEgypt';
                        //$success = 'INVALID_DATA';
                        $success = false;
                        $status = self::STATUS_ERROR;
                        $data = array('success' => $success, 'message' => $message, 'status' => $status);
                        $view = $this->view($data, 200);
                        return $this->handleView($view);
                    }
                }
            } else {
                // fon sa we make suffice emty
                if (!preg_match('/^[0-9]{8}$/', $iktissab_id)) {
                    //$success = 'INVALID_DATA';
                    $success = false;
                    $status = self::STATUS_ERROR;
                    $message = $this->get('translator')->trans('Please enter valid iktissab card number');
                    //$message = 'InvalidIktissabCardNumber';
                    $data = array('success' => $success,
                        'message' => $message, 'status' => $status);
                    $data = $data;
                    $view = $this->view($data, 200);
                    return $this->handleView($view);
                } else {
                    $first_ch = substr($iktissab_id, 0, 1);
                    if ($first_ch != 9) {
                        $message = $this->get('translator')->trans('Iktissab card number must start with 9 for Saudi arabia');
                        //$message = 'IktissabCardMustStartWith9ForSaudiArabia';
                        // $success = 'INVALID_DATA';
                        $success = false;
                        $status = self::STATUS_ERROR;
                        $data = array('success' => $success, 'message' => $message, 'status' => $status);
                        $view = $this->view($data, 200);
                        return $this->handleView($view);
                    }
                }
            }
            /***************/
            $url = "http://www.mobilywebservices.com/SMSWebService/SMSIntegration.asmx?wsdl";
            $sms = new SoapClient($url);
            // die();
            // rec_mobile, string msg, string acct_code, string acct_pwd, string id_no, string app_type
            /******/
            // get customer name using iktissab

            $language   = $this->getLocalParam($request);   // strtoupper($request->getLocale());
            $country_id = $this->countryPrefix($request);   // strtoupper($request->headers->get('country_id'));


            if ($country_id == 'EG') {
                $country_table_suffix = '_EG';
                $procedure_name = "iktissab.iktissab_egypt.dbo.get_otp";
                // egypt mobily credentials
                $data_credential = $this->mobileCredentials($country_table_suffix);
            } else {
                $country_table_suffix = '';
                $procedure_name = "iktissab.iktissab.dbo.get_otp";
                $data_credential = $this->mobileCredentials($country_table_suffix);
                // SAUDI ARABIA mobily credentials
            }

            $mobile_crdn = $data_credential["mobile_crdn"];
            $password_crdn = $data_credential["password_crdn"];
            $sender_crdn = $data_credential["sender_crdn"];


            $conn = $this->getConnEntityManager();

            $C_id = $iktissab_id;

            $stm_otp = $conn->prepare("SET NOCOUNT ON exec ".$procedure_name." @c_id = :cid");

            $stm_otp->bindValue("cid", $C_id);

            $stm_otp->execute();
            $result_otp = $stm_otp->fetchAll();
            $result_otp[0]['otp'];
            $result_otp[0]['msg'];

            if($result_otp != null )
            {
                if($result_otp[0]['otp'] > 0)
                {
                    $message   = $this->get('translator')->trans('You can get only three temporary code per day');
                    //$message = 'CustomerPasswordNotSend';
                    $success   = true;
                    $status    = self::STATUS_OK;
                    $data      = array('success' => $success, 'message' => $message, 'status' => $status , 'code' => $result_otp[0]['otp']);
                    $view      = $this->view($data, 200);
                    return $this->handleView($view);

                }
                else
                {
                    $message   = $this->get('translator')->trans('You can get only three temporary code per day');
                    //$message = 'CustomerPasswordNotSend';
                    $success   = false;
                    $status    = self::STATUS_OK;
                    $data      = array('success' => $success, 'message' => $message, 'status' => $status);
                    $view      = $this->view($data, 200);
                    return $this->handleView($view);
                }


            }
            else
            {
                $message   = $this->get('translator')->trans('Customer password not sent');
                //$message = 'CustomerPasswordNotSend';
                $success   = false;
                $status    = self::STATUS_OK;
                $data      = array('success' => $success, 'message' => $message, 'status' => $status);
                $view      = $this->view($data, 200);
                return $this->handleView($view);

            }

        } catch (\Exception $e) {
            $message   = $this->get('translator')->trans('Customer password not sent');
            //$message = 'CustomerPasswordNotSend';
            $success   = false;
            $status    = self::STATUS_ERROR;
            $data      = array('success' => $success, 'message' => $message, 'status' => $status);
            $view      = $this->view($data, 200);
            return $this->handleView($view);
        }




    }




    private function mobileCredentials($country_id)
    {
        if ($country_id == '_EG') {
            return $mobile_credentials = array(
                'mobile_crdn' => "Iktissab.eg",
                'password_crdn' => "Iktissab.eg*2016",
                'sender_crdn' => "Iktissab.eg"
            );
        }
        else
        {
            return $mobile_credentials = array(
                'mobile_crdn' => "Othaim",
                'password_crdn' => "0557554443",
                'sender_crdn' => "Iktissab",
            );
        }
    }


    private function check_mobile($mobile)
    {
        $mobile = trim($mobile);
        if (strlen($mobile) == 14) {
            //$mobile = substr($mobile, 5, 9);
            return $mobile;
        }
        if (strlen($mobile) == 13) {
            $mobile = substr($mobile, 4, 9);
            $mobile = "00966" . $mobile;
            return $mobile;
        } else if (strlen($mobile) == 9) {
            $mobile = "00966" . $mobile;
            return $mobile;
        } elseif (strlen($mobile) == 10) {
            $mobile = substr($mobile, 1, 9);
            $mobile = "00966" . $mobile;
            return $mobile;
        } elseif (strlen($mobile) == 12) {
            $mobile = substr($mobile, 3, 9);
            return $mobile = "00966" . $mobile;
        }
        return null;
    }


    public function check_mobile_newuser($mobile)
    {
        $mobile = trim($mobile);
        if (strlen($mobile) == 14) {
            $mobile = substr($mobile, 5, 9);
            return "0" . $mobile;

        }

        if (strlen($mobile) == 13) {
            $mobile = substr($mobile, 4, 9);
            return "0" . $mobile;
        } else if (strlen($mobile) == 9) {
            return "0" . $mobile;
        } elseif (strlen($mobile) == 10) {
            $mobile = substr($mobile, 1, 9);
            return "0" . $mobile;
        } elseif (strlen($mobile) == 12) {
            $mobile = substr($mobile, 3, 9);
            return "0" . $mobile;
        }
        return null;
    }

    public function check_mobile_newuser_EG($mobile)
    {
        $mobile = trim($mobile);
        if (strlen($mobile) == 14) {
            $mobile = substr($mobile, 5, 9);
            return "00201" . $mobile;

        }
        if (strlen($mobile) == 13) {
            $mobile = substr($mobile, 4, 9);
            return "00201" . $mobile;
        } else if (strlen($mobile) == 9) {
            return "00201" . $mobile;
        } elseif (strlen($mobile) == 10) {
            $mobile = substr($mobile, 1, 9);
            return "00201" . $mobile;
        } elseif (strlen($mobile) == 12) {
            $mobile = substr($mobile, 3, 9);
            return "00201" . $mobile;
        }
        return null;
    }


    private function check_mobile_EG($mobile)
    {
        $mobile = trim($mobile);
        if (strlen($mobile) == 14) {
            //$mobile = substr($mobile, 5, 9);
            return $mobile;
        }
        if (strlen($mobile) == 13) {
            $mobile = substr($mobile, 3, 10);
            $mobile = "0020" . $mobile;
            return $mobile;
        } else if (strlen($mobile) == 10) {
            $mobile = "0020" . $mobile;
            return $mobile;
        } elseif (strlen($mobile) == 12) {
            $mobile = substr($mobile, 2, 10);
            return $mobile = "0020" . $mobile;
        }
        return null;
    }


    /**
     * @param Request $request
     * @param $iktissab_id
     */

    public function getCustomer_transaction_countAction(Request $request, $iktissab_id)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        $em = $this->getDoctrine()->getManager("default2");
        /*****************/
        $country_id = strtoupper($request->headers->get('country_id'));
        $language = $this->getLocalParam($request); //strtoupper($request->getLocale());
        if ($language == "EN") {
            $language = 'EN';
        } else {
            $language = 'AR';
        }
        if ($country_id == 'EG') {
            $country_table_suffix = '_EG';
            $store_proc = '_egypt';
        } else {
            $country_table_suffix = '';
            $store_proc = '';
        }


        /************************/
        if ($country_id == 'EG') {
            $country_table_suffix = '_EG';
            if (!preg_match('/^[0-9]{8}$/', $iktissab_id)) {
                //$message = 'InvalidIktissabCardNumber';
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Please provide valid Iktissab card number'), 'status' => self::STATUS_ERROR), 200));
            } else {
                $first_ch = substr($iktissab_id, 0, 1);
                if ($first_ch != 5) {
                    //$message = 'IktissabCardStartWith5ForEgypt';
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Iktissab card number must start with 5 for egypt'), 'status' => self::STATUS_ERROR), 200));
                }
            }
        } else {
            // fon sa we make suffice emty
            $country_table_suffix = '';
            if (!preg_match('/^[0-9]{8}$/', $iktissab_id)) {
                // $message = 'InvalidIktissabCardNumber';
                $data = array('success' => false, 'message' => $this->get('translator')->trans('Please provide valid Iktissab card number'), 'status' => self::STATUS_ERROR);
                return $this->handleView($this->view($data, 200));
            } else {
                $first_ch = substr($iktissab_id, 0, 1);
                if ($first_ch != 9) {
                    //$message = 'IktissabCardMustStartWith9ForSaudiArabia';
                    $data = array('success' => false, 'message' => $this->get('translator')->trans('Iktissab card number must start with 9 for Saudi Arabia'), 'status' => self::STATUS_ERROR);
                    return $this->handleView($this->view($data, 200));
                }
            }
        }


        /************************/
        // $request->headers->get('country_id');
        // { "C_id":"92922296" }
        // print_r($data);
        // die();
        // $users_data = $data;
        // print_r($status_success);
        $C_id = $iktissab_id;
        // $country_id = 'sa';
        // $conn = $this->get('database_connection');
        $conn = $em->getConnection();
        try {
            $stm = $conn->prepare("SET NOCOUNT ON EXEC get_cust_transaction_count" . $store_proc . " @c_id = :cid");
            $stm->bindValue("cid", $C_id);
            $stm->execute();
            $result = $stm->fetchAll();
            // print_r($result);
            $count = $result[0]['transaction_count'];
            // $count   = $result;
            if ($count) {
                $data = array('success' => true, 'transaction_count' => $count, 'status' => self::STATUS_OK);
                return $this->handleView($this->view($data, 200));
            } else {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('No data available'), 'status' => self::STATUS_OK), 200));
            }
        } catch (\Exception $e) {
            //$message = 'InvalidException';
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }

    }


    /*
    * @param Request $request
    *
    */

    public function postCustomer_invoiceAction(Request $request)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        /*****************/
        //$dataJson   = '{ "C_id":"91000190", "store":"162" , "inv_date":"2017-05-31" , "pos_id":"107", "num":"19"}';
        $dataJson = $request->getContent();
        //  print_r($dataJson);
        $data = json_decode($dataJson, true);
        $input_data = $data;
        $C_id = $input_data['C_id'];
        $iktissab_id = $input_data['C_id'];
        $store = $input_data['store'];
        $inv_date = $input_data['inv_date'];
        $pos_id = $input_data['pos_id'];
        $num = $input_data['num'];

        $country_id = strtoupper($request->headers->get('country_id'));
        $language = $this->getLocalParam($request); //strtoupper($request->getLocale());


        if ($language == "EN") {
            $language = 'EN';
        } else {
            $language = 'AR';
        }
        if ($country_id == 'EG') {
            $country_table_suffix = '_EG';
            $store_proc = '_egypt';
        } else {
            $country_table_suffix = '';
            $store_proc = '';
        }
        /*********************************/
        $data_validation = $this->validateCard($iktissab_id, strtolower($country_id));
        if ($data_validation['valid'] == false) {
            return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
        }
        /************************/
        $conn = $this->getConnEntityManager();
        try {
            $page_no = $page_id;
            $stm = $conn->prepare("SET NOCOUNT ON EXEC get_invoice_items" . $store_proc . "  @c_id = :c_id ,@store =  :store , @inv_date =  :inv_date, 
			@pos_id = :pos_id , @num = :num");
            $stm->bindValue("c_id", $C_id);
            // this is just dummy date for excuting the procedure only
            $stm->bindValue("store", $store);
            $stm->bindValue("inv_date", $inv_date);
            $stm->bindValue("pos_id", $pos_id);
            $stm->bindValue("num", $num);
            $stm->execute();
            $result = $stm->fetchAll();
            $count = $result;
            if ($count) {
                return $this->handleView($this->view(array('success' => true, 'data' => $count, 'status' => self::STATUS_OK), 200));
            } else {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('No data available'), 'status' => self::STATUS_OK), 200));
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }


    /*
     * @param Request $request
     * @param $iktissab_id
     * @param $page_id
     */

    public function getCustomer_trans_bypageAction(Request $request, $iktissab_id, $page_id)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }
        /*****************/
        $country_id = strtoupper($request->headers->get('country_id'));
        $language = $this->getLocalParam($request); //strtoupper($request->getLocale());
        if ($language == "EN") {
            $language = 'EN';
        } else {
            $language = 'AR';
        }
        if ($country_id == 'EG') {
            $country_table_suffix = '_EG';
            $store_proc = '_egypt';
        } else {
            $country_table_suffix = '';
            $store_proc = '';
        }
        /*********************************/
        $data_validation = $this->validateCard($iktissab_id, strtolower($country_id));
        if ($data_validation['valid'] == false) {
            return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
        }
        /************************/
        $C_id = $iktissab_id;
        $conn = $this->getConnEntityManager();
        try {
            $page_no = $page_id;
            $stm = $conn->prepare("SET NOCOUNT ON EXEC get_cust_tran_by_page" . $store_proc . "  @cid = :cid , @trax_date_from =  :trax_date_from, @page_no = :page_no ");
            $stm->bindValue("cid", $C_id);
            // this is just dummy date for excuting the procedure only
            $stm->bindValue("trax_date_from", '2010-10-10');
            $stm->bindValue("page_no", $page_no);
            $stm->execute();
            $result = $stm->fetchAll();
            $count = $result;
            if ($count) {
                return $this->handleView($this->view(array('success' => true, 'data' => $count, 'status' => self::STATUS_OK), 200));
            } else {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('No data available'), 'status' => self::STATUS_OK), 200));
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }

    public function postAdd_faqlistAction(Request $request)
    {
        try {
            /*
             $dataJson = '{
                 "question_ar": "qeustion ar",
                 "answer_ar": "ans ar",
                 "question_en": "q en",
                 "answer_en": "a en",
                 "status": "1"
             }';
            */
            $dataJson = $request->getContent();
            $data = json_decode($dataJson, true);
            $user_data = $data;
            // $request = Request::createFromGlobals();
            $country_table_suffix = $this->tablePrefix($request);
            $conn = $this->getConnEntityManager();
            $question_ar = $user_data['question_ar'];
            $answer_ar = $user_data['answer_ar'];
            $question_en = $user_data['question_en'];
            $answer_en = $user_data['answer_en'];
            $status = $user_data['status'];
            $queryBuilder = $conn->createQueryBuilder();
            $process = 0;
            $stm = $queryBuilder
                ->insert('faqlist' . $country_table_suffix)
                ->values(array(
                        'question_ar' => '?', 'answer_ar' => '?', 'question_en' => '?', 'answer_en' => '?',
                        'status' => '?')
                )
                ->setParameter(0, $question_ar)
                ->setParameter(1, $answer_ar)
                ->setParameter(2, $question_en)
                ->setParameter(3, $answer_en)
                ->setParameter(4, $status);
            $val = $stm->execute();
            return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Record added successfully'), 'status' => self::STATUS_OK), 200));
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Unable to add new record'), 'status' => self::STATUS_ERROR), 200));
        }
    }

    /**
     * @param Request $request
     */

    public function getFaqlistAction(Request $request)
    {
        try {
            $country_table_suffix = $this->tablePrefix($request);

            $connection = $this->getConnEntityManager();
            $status_val = 1;
            $language = $this->getLocalParam($request); //strtoupper($request->getLocale());
            if ($language == "EN") {
                $language = 'en';
            } else {
                $language = 'ar';
            }
            $sql = $connection->prepare("SELECT question_" . $language . " as question , answer_" . $language . " as answer FROM faqlist" . $country_table_suffix . " WHERE status = ? ");
            $sql->bindValue(1, $status_val);
            $sql->execute();
            $result = $sql->fetchAll();
            if ($result) {
                $data = array('success' => true, 'data' => $result, 'message' => $this->get('translator')->trans('Record Found'), 'status' => self::STATUS_OK);
                $resp = ''; // todo:--- echo
                $resp = $this->createJson($data);
                return new Response($resp);
            }
            else
                {
                $data = array('success' => false, 'data' => '', 'message' => $this->get('translator')->trans('No record found'), 'status' => self::STATUS_OK);
                $resp = '';
                $resp = $this->createJson($data);
                return new Response($resp);
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception has occured'), 'status' => self::STATUS_ERROR), 200));
        }
    }


    /**
     * @param Request $request
     * @param $id
     */


    public function postUpdate_faqlistAction(Request $request, $id)
    {
        try {
            //$request    = Request::createFromGlobals();
            $country_table_suffix = $this->tablePrefix($request);
            $conn = $this->getConnEntityManager();
            $id = $id;
            if (!preg_match('/^[0-9]*$/', $id)) {
                // $message = 'InvalidIntegerValue';
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Please provide valid integer value'), 'status' => self::STATUS_ERROR), 200));
            }
            $dataJson = $request->getContent();
            $data = json_decode($dataJson, true);
            $data_values = array($question_ar = $data['question_ar'], $answer_ar = $data['answer_ar'], $question_en = $data['question_en'], $answer_en = $data['answer_en'],
                $status = $data['status'], $faqid = $id);
            //print_r($data_values);
            $stm = $conn->executeUpdate('UPDATE faqlist' . $country_table_suffix . ' SET question_ar = ?, answer_ar = ?,question_en = ?,
                                            answer_en = ?, status = ? WHERE id = ? ', $data_values);
            if ($stm == 1) {
                $data = array('success' => true, 'message' => $this->get('translator')->trans('Record has been updated'), 'status' => self::STATUS_OK);
                return new Response($this->createJson($data));
            } else if ($stm == 0) {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Record has not been updated'), 'status' => self::STATUS_OK), 200));
            }
        } catch (\Exception $e) {
            $data = array('success' => false, 'message' => $this->get('translator')->trans('Record has not been updated'), 'status' => self::STATUS_ERROR);
            $view = $this->view($data, 200);
            return $this->handleView($view);
        }
    }

    /**
     * @param Request $request
     * @param $ikt_id
     * @return Response
     */
    public function getBlacklisted_usersAction(Request $request, $ikt_id)
    {
        try {
            $iktissab_id = $ikt_id;
            $country_id = strtoupper($request->headers->get('country_id'));
            if ($country_id == 'EG') {
                $country_table_suffix = '_EG';
                $country_table_suffix_bl = '_egt';
            } else {
                $country_table_suffix = '';
                $country_table_suffix_bl = '_ksa';
            }
            $data_validation = $this->validateCard($iktissab_id, strtolower($country_id));
            if ($data_validation['valid'] == false) {
                return $this->handleView($this->view(array('success' => false, 'message' => $data_validation['message'], 'status' => self::STATUS_ERROR), 200));
            }
            $conn = $this->getConnEntityManager();
            $stm = $conn->prepare('SELECT C_id  FROM v_cust_black_listed' . $country_table_suffix_bl . '  WHERE C_id = ? ');
            $stm->bindValue(1, $iktissab_id);
            $stm->execute();
            $result = $stm->fetch();
            $result['C_id'];
            if ($result['C_id'] == $iktissab_id) {
                return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Please contact customer support.'), 'status' => self::STATUS_OK), 200));
            } else {
                return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('No record found'), 'status' => self::STATUS_OK), 200));
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }


    /**
     * @param Request $request
     *
     * @return Response
     */
    public function getAllarealistAction(Request $request)
    {
        try {
            $country_table_suffix = $this->tablePrefix($request);
            $conn = $this->getConnEntityManager();
            $stm = $conn->prepare('SELECT city_no, area_code ,  ename  , aname   FROM area_live' . $country_table_suffix);
            $stm->execute();
            $result = $stm->fetchAll();
            if ($result) {
                $data = array('success' => true, 'data' => $result, 'message' => $this->get('translator')->trans('Record found'), 'status' => self::STATUS_OK);
                return new Response($this->createJson($data));
            } else {
                $data = array('success' => false, 'data' => '', 'message' => $this->get('translator')->trans('No record found'), 'status' => self::STATUS_OK);
                return new Response($this->createJson($data));
            }
        } catch (\Exception $e) {
            // $message = 'InvalidException';
            $data = array('success' => false, 'data' => $result, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR);
            return new Response($this->createJson($data));
        }
    }

    /**
     * @param Request $request
     *
     * @return Response
     */

    public function getAlljoblistAction(Request $request)
    {
        try {
            //$request = Request::createFromGlobals();
            $country_id = $this->countryPrefix($request);
            if ($country_id == 'EG') {
                $store_proc = '_egypt';
            } else {
                $store_proc = '';
            }
            $conn = $this->getConnEntityManager();
            $stm = $conn->prepare("EXEC get_jobs" . $store_proc);
            $stm->execute();
            $result = $stm->fetchAll();
            if ($result) {
                $result_data = $result;
                return $this->handleView($this->view(array('success' => true, 'data' => $result_data, 'message' => $this->get('translator')->trans('Record found'), 'status' => self::STATUS_OK), 200));
            } else {
                $result_data = '';
                return $this->handleView($this->view(array('success' => false, 'data' => $result_data, 'message' => $this->get('translator')->trans('No record found'), 'status' => self::STATUS_OK), 200));
            }
        } catch (\Exception $e) {
            $result_data = '';
            return $this->handleView($this->view(array('success' => false, 'data' => $result_data, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }


    /**
     * @param Request $request
     *
     * @return Response
     */
    public function postCheckmailAction(Request $request)
    {
        try {
            $dataJson = $request->getContent();
            $data = json_decode($dataJson, true);
            $email = $data['email'];
            $country_id = $this->countryPrefix($request);  //strtoupper($request->headers->get('country_id'));
            $language = $this->getLocalParam($request); //strtoupper($request->getLocale());
            $country_table_suffix = $this->tablePrefix($request);
            // send { "city_id":"92922296"}
            /*
                $dataJson = $request->getContent();
                $data = json_decode($dataJson, true);
                $city_id = $data['city_id'];
            */
            /************************/
            if ($email != "") {
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Please provide valid email address'), 'status' => self::STATUS_ERROR), 200));
                }
            }
            $conn = $this->getConnEntityManager();
            $stm = $conn->prepare('SELECT email FROM cust_live' . $country_table_suffix . ' WHERE email = ? ');
            $stm->bindValue(1, $email);
            $stm->execute();
            $result = $stm->fetchAll();
            if ($result) {
                return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Email already exist'), 'status' => self::STATUS_OK), 200));
            } else {
                $stm = $conn->prepare('SELECT email   FROM cust_registration' . $country_table_suffix . ' WHERE email = ? and process != ? ');
                $stm->bindValue(1, $email);
                // process 3 means this email iktissab id is rejected and the email can
                // be used to registered or add it with other card id
                $stm->bindValue(2, 3);
                $stm->execute();
                $result = $stm->fetchAll();
                if ($result) {
                    return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Email already exist'), 'status' => self::STATUS_OK), 200));
                } else {
                    return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Email does not exist'), 'status' => self::STATUS_OK), 200));
                }
            }
        } catch (\Exception $e) {
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('An invalid exception occurred'), 'status' => self::STATUS_ERROR), 200));
        }
    }

    /**
     * @param Request $request
     * @return Response
     */
    public function postChange_passwordAction(Request $request)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }

        $view = null;
        $em = $this->getDoctrine()->getManager();
        $user = $em->getRepository("AppBundle:User")->find($this->get('security.token_storage')->getToken()->getUser()->getUsername());
        $parameter = json_decode($request->getContent());

        if (isset($parameter->secret)) {
            $user->setPassword($parameter->secret);
            $em->persist($user);
            $em->flush();
            $view = $this->view(['success' => true, 'status' => self::STATUS_OK, 'message' => $this->get('translator')->trans('Password changed successfully')], Response::HTTP_OK);
        } else {
            $view = $this->view(['success' => false, 'status' => self::STATUS_ERROR, 'message' => $this->get('translator')->trans('Cannot change password ')], Response::HTTP_OK);
        }

        return $this->handleView($view);
    }


    /**
     * @param Request $request
     * @return Response
     */
    public function postReset_passwordAction(Request $request)
    {
        $view = null;
        $parameter = json_decode($request->getContent());

        $em = $this->getDoctrine()->getManager();
        $user = $em->getRepository("AppBundle:User")->find($parameter->C_id);

        if (isset($parameter->secret)) {
            $user->setPassword($parameter->secret);
            $em->persist($user);
            $em->flush();
            $view = $this->view(['success' => true, 'status' => self::STATUS_OK, 'message' => $this->get('translator')->trans('Password changed successfully')], Response::HTTP_OK);
        } else {
            $view = $this->view(['success' => false, 'status' => self::STATUS_ERROR, 'message' => $this->get('translator')->trans('Cannot change password ')], Response::HTTP_OK);
        }

        return $this->handleView($view);


    }




    public function postChange_emailAction(Request $request)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }

        $view = null;
        $em = $this->getDoctrine()->getManager();
        $user = $em->getRepository("AppBundle:User")->find($this->get('security.token_storage')->getToken()->getUser()->getUsername());
        $parameter = json_decode($request->getContent());
        if (isset($parameter->email)) {
            $user->setEmail($parameter->email);
            $em->persist($user);
            $em->flush();
            $view = $this->view(['success' => true, 'status' => self::STATUS_OK, 'message' => $this->get('translator')->trans('Email changed successfully')], Response::HTTP_OK);
        } else {
            $view = $this->view(['success' => false, 'status' => self::STATUS_ERROR, 'message' => $this->get('translator')->trans('Cannot change Email')], Response::HTTP_OK);
        }

        return $this->handleView($view);
    }

    public function postChange_cardAction(Request $request)
    {
        if (!$this->isRoleUser()) {
            return $this->unAuthorizedResponse;
        }

        $view = null;
        $em = $this->getDoctrine()->getManager();
        $user = $em->getRepository("AppBundle:User")->find($this->get('security.token_storage')->getToken()->getUser()->getUsername());
        $parameter = json_decode($request->getContent());
        if (isset($parameter->card)) {
            $user->setIktCardNo($parameter->card);
            $em->persist($user);
            $em->flush();
            $view = $this->view(['success' => true, 'status' => self::STATUS_OK, 'message' => $this->get('translator')->trans('Card changed successfully')], Response::HTTP_OK);
        } else {
            $view = $this->view(['success' => false, 'status' => self::STATUS_ERROR, 'message' => $this->get('translator')->trans('Cannot change Card')], Response::HTTP_OK);
        }

        return $this->handleView($view);
    }

    private function Emailexist($email, $country_id, $C_id)
    {
        try {
            $em = $this->getDoctrine()->getManager("default2");
            $request = Request::createFromGlobals();
            $email = $email;
            $country_id = strtoupper($country_id);
            $language = $this->getLocalParam($request); //strtoupper($request->getLocale());
            if ($language == "EN") {
                $language = 'EN';
            } else {
                $language = 'AR';
            }

            if ($country_id == 'EG') {
                $country_table_suffix = '_EG';
            } else {
                $country_table_suffix = '';
            }

            if ($email != "") {
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return $data = array('success' => false, 'message' => $this->get('translator')->trans('Invalid email address'), 'status' => self::STATUS_ERROR);
                }
            }

            $conn = $em->getConnection();
            $stm = $conn->prepare('SELECT * FROM cust_live' . $country_table_suffix . ' WHERE ( email = ? AND C_id != ? ) ');
            $stm->bindValue(1, $email);
            $stm->bindValue(2, $C_id);
            $stm->execute();
            $result = $stm->fetchAll();
            if ($result) {
                return $data = array('success' => true, 'status' => self::STATUS_OK);
            } else {
                $conn = $em->getConnection();
                $stm = $conn->prepare('SELECT *   FROM cust_registration' . $country_table_suffix . ' WHERE ( email = ? AND C_id != ? ) ');
                $stm->bindValue(1, $email);
                $stm->bindValue(2, $C_id);
                $stm->execute();
                $result = $stm->fetchAll();
                if ($result) {
                    return $data = array('success' => true, 'status' => self::STATUS_OK);
                } else {
                    return $data = array('success' => false, 'status' => self::STATUS_OK);
                }
            }
        } catch (\Exception $e) {
            return $data = array('success' => false, 'status' => self::STATUS_ERROR);
        }
    }


    private function getAllCities($tablePrefix, $language)
    {
        $map = ["EN" => "ename", "AR" => "aname"];
        $conn = $this->getDoctrine()->getManager('default2')->getConnection();
        if($tablePrefix == '_EG')
        {
            $query = 'SELECT city_no, ' . $map[$language] . ' as name  FROM city_live' . $tablePrefix;
        }
        else
        {
            $query = 'SELECT city_no, ' . $map[$language] . ' as name  FROM city_live' . $tablePrefix.' WHERE city_no != 999 ';
        }
        $stm = $conn->prepare($query);
        $stm->execute();
        return $stm->fetchAll();
    }

    private function getAllAreas($tablePrefix, $language)
    {

        $map = ["AR" => "aname", "EN" => "ename"];
        // remove this line its only for testing todo:sohail
        //tablePrefix = '';
        $conn = $this->getDoctrine()->getManager('default2')->getConnection();

        $query = 'SELECT city_no, area_code, ' . $map[$language] . ' as name  FROM area_live' . $tablePrefix;

        // $query = 'SELECT city_no, area_code, '. $map[$language].' as name  FROM area_live';
        $stm = $conn->prepare($query);
        $stm->execute();
        return $stm->fetchAll();
    }

    private function getAllJobs($tablePrefix, $language)
    {

        $map = "adesc";
        if ($language == 'EN') $map = 'edesc';
        try {
            $tablePrefix = ($tablePrefix == "_EG") ? "_egypt" : "";
            $conn = $this->getDoctrine()->getManager('default2')->getConnection();
            $query = 'EXEC get_jobs' . $tablePrefix;
            //echo $query;die();
            $stm = $conn->prepare($query);

            $stm->execute();
            $data = $stm->fetchAll();

            $returnData = [];
            foreach ($data as $item) {
                $returnData [] = ['name' => $item[$map], 'job_no' => $item['job_no']];
            }

            return $returnData;

        } catch (Exception $ecx) {
            //var_dump($ecx);die();
        }

    }

    public function getCities_areas_and_jobsAction(Request $request)
    {
        $tablePrefix = $this->getTablePrefix($request);
        $language = $this->getLanguage($request);
        $cities = $this->getAllCities($tablePrefix, $language);
        $areas = $this->getAllAreas($tablePrefix, $language);
        $jobs = $this->getAllJobs($tablePrefix, $language);

        $data = ["cities" => $cities, "areas" => $areas, "jobs" => $jobs];

        $view = $this->view($data, 200);

        return $this->handleView($view);
    }


    private function createJson($data)
    {
        try {
            $encoders = array(new XmlEncoder(), new JsonEncoder());
            $normalizers = array(new ObjectNormalizer());
            $serializer = new Serializer($normalizers, $encoders);
            $data_decode_json = $data;
            $jsonContent = $serializer->serialize($data_decode_json, 'json');
            return $jsonContent;
        } catch (Exception $e) {
            $message = 'An invalid exception occurred';
            $success = false;
            $status = self::STATUS_ERROR;
            $data = array('success' => $success,
                'message' => $message, 'status' => $status
            );
            return $jsonContent = $serializer->serialize($data, 'json');
        }
    }


    private function tablePrefix(Request $request)
    {

        try {
            $country_id = strtoupper($request->headers->get('country_id'));
            if ($country_id != "" && $country_id != null) {
                if ($country_id == 'EG') {
                    return '_' . $country_id;
                } else {
                    return '';
                }

            } else {
                return '';
            }
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }

    private function countryPrefix(Request $request)
    {
        try {
            $country_id = strtoupper($request->headers->get('country_id'));
            if ($country_id != "" && $country_id != null) {
                if ($country_id == 'EG') {
                    return $country_id;
                } else {
                    return '';
                }
            } else {
                return '';
            }
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }



    private function getConnEntityManager()
    {
        $em = $this->getDoctrine()->getManager("default2");
        return $conn = $em->getConnection();
    }

    private function getLocalParam(Request $request)
    {
        if ($request->getLocale() != '' && $request->getLocale() != null) {
            return strtoupper($request->getLocale());
        } else {
            $default = 'AR';
            return $default;
        }
    }

    private function validateCard($card, $country)
    {
        $iktissab_id = $card;
        $country_id = $country;
        $data_validate['valid'] = true;
        $data_validate['message'] = '';
        if ($country_id == 'eg') {
            if (!preg_match(self::IKTCARD_EG_PATTERN, $iktissab_id)) {
                $data_validate = array('valid' => false, 'message' => $this->get('translator')->trans('Please provide valid Iktissab card number'));
                return $data_validate;
            } else {
                $first_ch = substr($iktissab_id, 0, 1);
                if ($first_ch != 5) {
                    $data_validate = array('valid' => false, 'message' => $this->get('translator')->trans('Iktissab card number must start with 5 for Egypt'));
                    return $data_validate;
                }
            }
        } else {
            if (!preg_match(self::IKTCARD_SA_PATTERN, $iktissab_id)) {
                return $data_validate = array('valid' => false, 'message' => $this->get('translator')->trans('Please provide valid Iktissab card number'));
            } else {
                $first_ch = substr($iktissab_id, 0, 1);
                if ($first_ch != 9) {
                    return $data_validate = array('valid' => false, 'message' => $this->get('translator')->trans('Iktissab card number must start with 9 for Saudi Arabia'));
                }
            }
        }
        return $data_validate;
    }


    private function validateSSN($iqama_ssn_id, $country)
    {
        $data_validate['valid'] = true;
        $data_validate['message'] = '';
        if ($country == 'eg') {
            if (!preg_match(self::SSN_EG_PATTERN, $iqama_ssn_id)) {
                return $data_validate = array('valid' => false, 'message' => $this->get('translator')->trans('Iqama Id/SSN must be 14 digits for Egypt'));
            }
        } else {
            if (!preg_match(self::SSN_SA_PATTERN, $iqama_ssn_id)) {
                return $data_validate = array('valid' => false, 'message' => $this->get('translator')->trans('Iqama Id/SSN must be 10 digits for Saudi Arabia'));
            }
        }

        //THIS CODE IS HIDDEN FOR DEVELOPEMNT WILL BE ENABLED AFTER TESTING FOR PRODUCTION
        //if($country == 'sa')
        //{
        //    $validateIqama = $this->validateIqama($iqama_ssn_id);
        //    if($validateIqama == 'false') {
        //        return $data_validate = array('valid' => false, 'message' => $this->get('translator')->trans('Iqama Id/SSN is not valid'));
        //    }
        //}
        return $data_validate;
    }

    public function validateIqama($iqama)
    {
        try
        {
            $evenSum = 0;
            $oddSum = 0;
            $entireSum = 0;
            for ($i = 0; $i < strlen($iqama); $i++) {
                $temp = '';
                if ($i % 2) { // odd number

                    $oddSum = $oddSum + $iqama[$i];

                } else {
                    //even
                    $multE = $iqama[$i] * 2;
                    if (strlen($multE) > 1) {
                        $temp = (string)$multE;
                        $evenSum = $evenSum + ($temp[0] + $temp[1]);
                    } else {
                        $evenSum = $evenSum + $multE;
                    }
                }
            }
            $entireSum = $evenSum + $oddSum;
            if (($entireSum % 10) == 0) {
                return true;
            } else {
                return false;
            }

        }catch(\Exception $e){
            return false;
        }
    }

    /**
     * @param Request $request
     * @return Response
     */
    private function createLogs(Request $request, $logData)
    {
        $C_id     = $logData['C_id'];
        $Comments = $logData['comments'];
        $Status   = $logData['status'];
        $Dated    = date("Y-m-d H:i:s");
        $country_table_suffix = $this->tablePrefix($request);
        $conn = $this->getConnEntityManager();
        $queryBuilder = $conn->createQueryBuilder();
        $stm_qb_cname = $queryBuilder
        ->insert('cust_registration_log' . $country_table_suffix)
        ->values(
        array( 'C_id' => '?', 'Comments' => '?', 'Status' => '?', 'Dated' => '?', ))
        ->setParameter(0, $C_id)
        ->setParameter(1, $Comments)
        ->setParameter(2, $Status)
        ->setParameter(3, $Dated);
        $stm_qb_cname_res = $stm_qb_cname->execute();
        if($stm_qb_cname_res == true){
            return true;
        }
        else {
         return false;
        }

    }


    /**
     * @param Request $request
     * @return Response
     */
    public function postCreate_offlineuserAction(Request $request)
    {
        if(!$this->isRoleUser()){
            $this->unAuthorizedResponse;
        }
        try
        {
            $em = $this->getDoctrine()->getManager();
            $user = new User();
            //$date = new DateTime();
            //$date->getTimestamp();
            $date = strtotime(date('Y-m-d'));
            // $user = $em->getRepository("AppBundle:User")->find($this->get('security.token_storage')->getToken()->getUser()->getUsername());
            $parameter = json_decode($request->getContent());
            //print_r($parameter);exit;
            if (isset($parameter)) {
                $conn = $em->getConnection();
                $queryBuilder = $conn->createQueryBuilder();

                $stm_new = $conn->prepare('SELECT * FROM user WHERE ikt_card_no = ?   ');
                //here $new_value is the new iktissab card id
                $stm_new->bindValue(1,$parameter->C_id);
                $stm_new->execute();
                $newdata = $stm_new->fetch();
                if (empty($newdata) && $newdata == null ) {
                    $user->setIktCardNo($parameter->C_id);
                    $user->setEmail($parameter->email);
                    $user->setPassword($parameter->password);
                    $user->setStatus($parameter->status);
                    $user->setCountry($parameter->country);
                    $user->setRegDate($date);
                    //$user->setActivationSource($parameter->ActivationSource);
                    $em->persist($user);
                    $em->flush();
                    return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Record added successfully'), 'status' => self::STATUS_OK), 200));
                }else{
                    $data_values = array(

                        $parameter->email,
                        $parameter->country,
                        $parameter->password,
                        $parameter->C_id
                    );
                    // print_r($data_values);
                    $stm = $conn->executeUpdate('UPDATE user SET  
                                                            email       = ?,
                                                            country    = ?,
                                                            password    = ?
                                                            
                                                            WHERE ikt_card_no = ?  ', $data_values);
                    return $this->handleView($this->view(array('success' => true, 'message' => $this->get('translator')->trans('Record has been updated'), 'status' => self::STATUS_OK), 200));

                }
            } else {
                return $this->handleView($this->view(array('success' => false, 'message' =>  $this->get('translator')->trans('Unable to update record'), 'status' => self::STATUS_OK), 200));
            }
        }
        catch(\Exception $e){
            return $this->handleView($this->view(array('success' => false, 'message' => $this->get('translator')->trans('Unable to update record'), 'status' => self::STATUS_ERROR), 200));
        }



    }


    /**
     * @param Request $request
     * @return Response
     */
    public function getMobIqamaId($C_id , $country_table_suffix){
        $conn = $this->getConnEntityManager();
        $qtr_mob_iqama_id = $conn->prepare('SELECT mobile , ID_no FROM cust_live' . $country_table_suffix . ' WHERE C_id = ? ');
        //here $new_value is the new iktissab card id
        $qtr_mob_iqama_id->bindValue(1, $C_id);
        $qtr_mob_iqama_id->execute();
        $mob_iqama_data = $qtr_mob_iqama_id->fetch();
        return $mob_iqama_data;

    }



}